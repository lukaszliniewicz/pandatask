//! Password-protected logical recovery archives.
//!
//! This deliberately exports captures, not the SQLite database or the OS-vault
//! key. Importing always encrypts the logical records again with the receiving
//! spool key, so an archive is portable to a healthy Capture installation without
//! extending the webview's file, database, or credential authority.

use std::{
    collections::HashSet,
    ffi::{OsStr, OsString},
    fs::{self, File},
    io::{Read, Write},
    path::Path,
};

#[cfg(windows)]
use std::fs::OpenOptions;

use argon2::{Algorithm, Argon2, Params, Version};
use chacha20poly1305::{
    XChaCha20Poly1305, XNonce,
    aead::{Aead, KeyInit, Payload},
};
use serde::Serialize;
use unicode_normalization::UnicodeNormalization;
use uuid::{Uuid, Variant};
use zeroize::{Zeroize, Zeroizing};

use crate::{
    capture::{
        AttachmentDescriptor, MAX_CAPTURE_ATTACHMENTS, MAX_CAPTURE_BYTES,
        MAX_CAPTURE_ENVELOPE_BYTES, PayloadFormat, decode_capture_payload_details,
        validate_attachment_descriptor,
    },
    error::{CaptureError, Result},
};

#[cfg(test)]
use crate::capture::encode_text_capture;

const ARCHIVE_MAGIC: &[u8; 4] = b"CCRA";
const ARCHIVE_FORMAT_VERSION: u8 = 1;
/// v5 retains the v4 attachment record and adds an explicitly framed pending
/// annotation intent. v6 marks archives that carry capture envelopes with the
/// optional title, task destination or client name fields (or a draft with those
/// fields). v7 marks archives that carry a Markdown content format. Older payload
/// versions remain parseable for backwards compatibility.
pub(crate) const ARCHIVE_PAYLOAD_VERSION: u8 = 7;
pub(crate) const METADATA_ARCHIVE_PAYLOAD_VERSION: u8 = 6;
const ANNOTATION_ARCHIVE_PAYLOAD_VERSION: u8 = 5;
const PREVIOUS_ATTACHMENT_ARCHIVE_PAYLOAD_VERSION: u8 = 4;
const PREVIOUS_ARCHIVE_PAYLOAD_VERSION: u8 = 3;
const PREVIOUS_LEGACY_ARCHIVE_PAYLOAD_VERSION: u8 = 2;
const LEGACY_ARCHIVE_PAYLOAD_VERSION: u8 = 1;
const ARCHIVE_AEAD_XCHACHA20POLY1305: u8 = 1;
const ARCHIVE_KDF_ARGON2ID: u8 = 1;
const ARCHIVE_ARGON2_VERSION: u8 = 0x13;
const ARCHIVE_PASSWORD_NFC_UTF8: u8 = 1;
const ARCHIVE_CONTENT_CAPTURE_RECORDS: u8 = 1;
const ARCHIVE_RESERVED: u8 = 0;
pub(crate) const ARCHIVE_HEADER_LENGTH: usize = 80;
const ARCHIVE_SALT_LENGTH: usize = 16;
const ARCHIVE_NONCE_LENGTH: usize = 24;
const ARCHIVE_TAG_LENGTH: usize = 16;
const ARCHIVE_KEY_LENGTH: usize = 32;

const ARGON2_MEMORY_KIB: u32 = 65_536;
const ARGON2_TIME_COST: u32 = 3;
const ARGON2_PARALLELISM: u32 = 4;

pub const MAX_RECOVERY_ARCHIVE_BYTES: usize = 128 * 1024 * 1024;
pub const MAX_RECOVERY_CAPTURE_COUNT: usize = 100_000;
const MAX_RECOVERY_PASSPHRASE_BYTES: usize = 1024;
pub(crate) const MAX_ARCHIVE_IDEMPOTENCY_KEY_BYTES: usize = 256;
const MAX_ARCHIVE_ATTACHMENT_DESCRIPTOR_BYTES: usize = 8 * 1024;

const PAYLOAD_MAGIC: &[u8; 4] = b"CCAP";
const PAYLOAD_HEADER_LENGTH: usize = 9;
const MAX_ARCHIVE_PLAINTEXT_BYTES: usize =
    MAX_RECOVERY_ARCHIVE_BYTES - ARCHIVE_HEADER_LENGTH - ARCHIVE_TAG_LENGTH;

/// A logical capture held only while exporting or validating an import. Both the
/// archive payload and this in-memory text are zeroized when practical.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub(crate) enum ArchivedAppendIntent {
    None,
    Pending,
    Acknowledged,
}

impl ArchivedAppendIntent {
    fn archive_tag(self) -> u8 {
        match self {
            Self::None => 0,
            Self::Pending => 1,
            Self::Acknowledged => 2,
        }
    }
    fn from_archive_tag(value: u8) -> Result<Self> {
        match value {
            0 => Ok(Self::None),
            1 => Ok(Self::Pending),
            2 => Ok(Self::Acknowledged),
            _ => Err(CaptureError::InvalidRecoveryArchive),
        }
    }
}

pub(crate) struct ArchivedCapture {
    pub(crate) capture_id: String,
    pub(crate) created_at_ms: i64,
    pub(crate) updated_at_ms: i64,
    pub(crate) idempotency_key: Zeroizing<String>,
    pub(crate) text: Zeroizing<String>,
    /// v2/v3 archives retain both the raw bytes and their persisted discriminator.
    /// V1 is mapped to `LegacyBareText` on read, never inferred from byte magic.
    pub(crate) payload: Zeroizing<Vec<u8>>,
    pub(crate) payload_format: PayloadFormat,
    pub(crate) append_intent: ArchivedAppendIntent,
    pub(crate) legacy_archive_v1: bool,
    /// v4 plaintext attachment material is held only in the outer encrypted
    /// archive payload and is zeroized after import/export processing. Older
    /// archives always decode to an empty list.
    pub(crate) attachments: Vec<ArchivedAttachment>,
    /// A screenshot may have one durable, unfinished annotation workflow.
    /// Completed workflows are reconstructed from the encrypted child envelope
    /// instead, so the two forms never coexist in a valid archive.
    pub(crate) annotation_intent: Option<ArchivedAnnotationIntent>,
}

#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub(crate) enum ArchivedAnnotationIntentMode {
    Write,
    Speak,
}

impl ArchivedAnnotationIntentMode {
    fn archive_tag(self) -> u8 {
        match self {
            Self::Write => 1,
            Self::Speak => 2,
        }
    }

    fn from_archive_tag(value: u8) -> Result<Self> {
        match value {
            1 => Ok(Self::Write),
            2 => Ok(Self::Speak),
            _ => Err(CaptureError::InvalidRecoveryArchive),
        }
    }
}

/// An unfinished screenshot annotation workflow held only inside the outer
/// recovery AEAD. `draft` is present for write intents (including an empty
/// draft) and absent for speak intents.
#[derive(Clone)]
pub(crate) struct ArchivedAnnotationIntent {
    pub(crate) parent_capture_id: String,
    pub(crate) intent_id: String,
    pub(crate) mode: ArchivedAnnotationIntentMode,
    pub(crate) created_at_ms: i64,
    pub(crate) updated_at_ms: i64,
    pub(crate) draft: Option<Zeroizing<String>>,
}

/// An attachment's semantic descriptor plus its plaintext bytes. The archive
/// outer AEAD authenticates this framing; import additionally requires this
/// descriptor to exactly match the encrypted capture envelope before writing a
/// local encrypted blob.
pub(crate) struct ArchivedAttachment {
    pub(crate) descriptor: AttachmentDescriptor,
    pub(crate) bytes: Zeroizing<Vec<u8>>,
}

/// The non-body fields used to calculate a v4 recovery archive before an
/// exporter opens any attachment blob. `attachments` deliberately carries
/// descriptors only for this calculation; `bytes` remain unread until the
/// aggregate authenticated archive bound has passed.
pub(crate) struct ArchiveV4LogicalRecord<'a> {
    pub(crate) capture_id: &'a str,
    pub(crate) created_at_ms: i64,
    pub(crate) updated_at_ms: i64,
    pub(crate) idempotency_key: &'a str,
    pub(crate) payload: &'a [u8],
    pub(crate) attachments: &'a [ArchivedAttachment],
    pub(crate) annotation_intent: Option<&'a ArchivedAnnotationIntent>,
}

/// Bounded, archive-wide v4 size and identity preflight. Export feeds this one
/// decrypted capture at a time, so only replay identities (rather than every
/// plaintext envelope) survive the first pass.
pub(crate) struct ArchiveV4LogicalSizeAccumulator {
    capture_count: usize,
    total: usize,
    capture_ids: HashSet<String>,
    idempotency_keys: HashSet<String>,
}

impl ArchiveV4LogicalSizeAccumulator {
    pub(crate) fn new() -> Self {
        Self {
            capture_count: 0,
            total: PAYLOAD_HEADER_LENGTH,
            capture_ids: HashSet::new(),
            idempotency_keys: HashSet::new(),
        }
    }

    /// Adds exactly one logical record without consuming any attachment body.
    /// The checked aggregate limit is enforced as each record is seen, before
    /// an exporter reaches the second materialization pass.
    pub(crate) fn push(&mut self, record: &ArchiveV4LogicalRecord<'_>) -> Result<()> {
        self.capture_count = self
            .capture_count
            .checked_add(1)
            .ok_or(CaptureError::RecoveryUnavailable)?;
        if self.capture_count > MAX_RECOVERY_CAPTURE_COUNT {
            return Err(CaptureError::RecoveryUnavailable);
        }
        validate_archive_record_header(
            record.capture_id,
            record.created_at_ms,
            record.updated_at_ms,
        )?;
        if !self.capture_ids.insert(record.capture_id.to_owned())
            || !self
                .idempotency_keys
                .insert(record.idempotency_key.to_owned())
        {
            return Err(CaptureError::InvalidRecoveryArchive);
        }
        let encoded_record_size = archive_v4_logical_record_size(record)?;
        self.total = self
            .total
            .checked_add(16 + 8 + 8 + 4)
            .and_then(|current| current.checked_add(encoded_record_size))
            .ok_or(CaptureError::RecoveryUnavailable)?;
        if self.total > MAX_ARCHIVE_PLAINTEXT_BYTES {
            return Err(CaptureError::RecoveryUnavailable);
        }
        Ok(())
    }

    pub(crate) fn finish(self) -> Result<usize> {
        if self.total > MAX_ARCHIVE_PLAINTEXT_BYTES {
            return Err(CaptureError::RecoveryUnavailable);
        }
        Ok(self.total)
    }
}

#[derive(Debug, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct RecoveryExportReceipt {
    pub cancelled: bool,
    pub capture_count: u32,
}

#[derive(Debug, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct RecoveryImportReceipt {
    pub cancelled: bool,
    pub imported_count: u32,
    pub skipped_count: u32,
}

#[derive(Clone, Copy)]
struct ArchiveHeader {
    payload_version: u8,
    salt: [u8; ARCHIVE_SALT_LENGTH],
    nonce: [u8; ARCHIVE_NONCE_LENGTH],
    plaintext_length: u64,
    ciphertext_length: u64,
}

impl ArchiveHeader {
    fn new(
        salt: [u8; ARCHIVE_SALT_LENGTH],
        nonce: [u8; ARCHIVE_NONCE_LENGTH],
        plaintext_length: usize,
    ) -> Result<Self> {
        let plaintext_length =
            u64::try_from(plaintext_length).map_err(|_| CaptureError::RecoveryUnavailable)?;
        let ciphertext_length = plaintext_length
            .checked_add(u64::try_from(ARCHIVE_TAG_LENGTH).expect("tag length fits"))
            .ok_or(CaptureError::RecoveryUnavailable)?;
        Ok(Self {
            payload_version: ARCHIVE_PAYLOAD_VERSION,
            salt,
            nonce,
            plaintext_length,
            ciphertext_length,
        })
    }

    fn serialize(self) -> [u8; ARCHIVE_HEADER_LENGTH] {
        let mut bytes = [0_u8; ARCHIVE_HEADER_LENGTH];
        bytes[0..4].copy_from_slice(ARCHIVE_MAGIC);
        bytes[4] = ARCHIVE_FORMAT_VERSION;
        bytes[5] = self.payload_version;
        bytes[6] = ARCHIVE_AEAD_XCHACHA20POLY1305;
        bytes[7] = ARCHIVE_KDF_ARGON2ID;
        bytes[8] = ARCHIVE_ARGON2_VERSION;
        bytes[9] = ARCHIVE_PASSWORD_NFC_UTF8;
        bytes[10] = ARCHIVE_CONTENT_CAPTURE_RECORDS;
        bytes[11] = ARCHIVE_RESERVED;
        bytes[12..16].copy_from_slice(&ARGON2_MEMORY_KIB.to_be_bytes());
        bytes[16..20].copy_from_slice(&ARGON2_TIME_COST.to_be_bytes());
        bytes[20..24].copy_from_slice(&ARGON2_PARALLELISM.to_be_bytes());
        bytes[24..40].copy_from_slice(&self.salt);
        bytes[40..64].copy_from_slice(&self.nonce);
        bytes[64..72].copy_from_slice(&self.plaintext_length.to_be_bytes());
        bytes[72..80].copy_from_slice(&self.ciphertext_length.to_be_bytes());
        bytes
    }

    fn parse(bytes: &[u8]) -> Result<Self> {
        if bytes.len() < ARCHIVE_HEADER_LENGTH {
            return Err(CaptureError::InvalidRecoveryArchive);
        }
        let header = &bytes[..ARCHIVE_HEADER_LENGTH];
        if header[0..4] != ARCHIVE_MAGIC[..]
            || header[4] != ARCHIVE_FORMAT_VERSION
            || !matches!(
                header[5],
                LEGACY_ARCHIVE_PAYLOAD_VERSION
                    | PREVIOUS_LEGACY_ARCHIVE_PAYLOAD_VERSION
                    | PREVIOUS_ARCHIVE_PAYLOAD_VERSION
                    | PREVIOUS_ATTACHMENT_ARCHIVE_PAYLOAD_VERSION
                    | ANNOTATION_ARCHIVE_PAYLOAD_VERSION
                    | METADATA_ARCHIVE_PAYLOAD_VERSION
                    | ARCHIVE_PAYLOAD_VERSION
            )
            || header[6] != ARCHIVE_AEAD_XCHACHA20POLY1305
            || header[7] != ARCHIVE_KDF_ARGON2ID
            || header[8] != ARCHIVE_ARGON2_VERSION
            || header[9] != ARCHIVE_PASSWORD_NFC_UTF8
            || header[10] != ARCHIVE_CONTENT_CAPTURE_RECORDS
            || header[11] != ARCHIVE_RESERVED
            || read_u32(&header[12..16])? != ARGON2_MEMORY_KIB
            || read_u32(&header[16..20])? != ARGON2_TIME_COST
            || read_u32(&header[20..24])? != ARGON2_PARALLELISM
        {
            return Err(CaptureError::InvalidRecoveryArchive);
        }

        let mut salt = [0_u8; ARCHIVE_SALT_LENGTH];
        salt.copy_from_slice(&header[24..40]);
        let mut nonce = [0_u8; ARCHIVE_NONCE_LENGTH];
        nonce.copy_from_slice(&header[40..64]);
        let plaintext_length = read_u64(&header[64..72])?;
        let ciphertext_length = read_u64(&header[72..80])?;
        let max_payload = u64::try_from(MAX_RECOVERY_ARCHIVE_BYTES)
            .map_err(|_| CaptureError::InvalidRecoveryArchive)?;
        if plaintext_length > max_payload
            || ciphertext_length > max_payload
            || ciphertext_length
                != plaintext_length
                    .checked_add(u64::try_from(ARCHIVE_TAG_LENGTH).expect("tag length fits"))
                    .ok_or(CaptureError::InvalidRecoveryArchive)?
        {
            return Err(CaptureError::InvalidRecoveryArchive);
        }
        let total_length = ARCHIVE_HEADER_LENGTH
            .checked_add(
                usize::try_from(ciphertext_length)
                    .map_err(|_| CaptureError::InvalidRecoveryArchive)?,
            )
            .ok_or(CaptureError::InvalidRecoveryArchive)?;
        if total_length != bytes.len() || total_length > MAX_RECOVERY_ARCHIVE_BYTES {
            return Err(CaptureError::InvalidRecoveryArchive);
        }

        Ok(Self {
            payload_version: header[5],
            salt,
            nonce,
            plaintext_length,
            ciphertext_length,
        })
    }
}

pub(crate) fn write_recovery_archive(
    destination: &Path,
    captures: Vec<ArchivedCapture>,
    passphrase: &str,
) -> Result<u32> {
    write_recovery_archive_with_version_flag(destination, captures, passphrase, None)
}

pub(crate) fn write_recovery_archive_for_set(
    destination: &Path,
    captures: Vec<ArchivedCapture>,
    passphrase: &str,
    forced_payload_version: Option<u8>,
) -> Result<u32> {
    write_recovery_archive_with_version_flag(
        destination,
        captures,
        passphrase,
        forced_payload_version,
    )
}

fn write_recovery_archive_with_version_flag(
    destination: &Path,
    captures: Vec<ArchivedCapture>,
    passphrase: &str,
    forced_payload_version: Option<u8>,
) -> Result<u32> {
    let capture_count =
        u32::try_from(captures.len()).map_err(|_| CaptureError::RecoveryUnavailable)?;
    let required = archive_payload_version(&captures)?;
    let payload_version = forced_payload_version.map_or(required, |forced| required.max(forced));
    let archive = create_archive_with_version(captures, passphrase, payload_version)?;
    publish_archive(destination, &archive)?;
    Ok(capture_count)
}

pub(crate) fn supported_archive_payload_version(version: u8) -> bool {
    matches!(
        version,
        LEGACY_ARCHIVE_PAYLOAD_VERSION
            | PREVIOUS_LEGACY_ARCHIVE_PAYLOAD_VERSION
            | PREVIOUS_ARCHIVE_PAYLOAD_VERSION
            | PREVIOUS_ATTACHMENT_ARCHIVE_PAYLOAD_VERSION
            | ANNOTATION_ARCHIVE_PAYLOAD_VERSION
            | METADATA_ARCHIVE_PAYLOAD_VERSION
            | ARCHIVE_PAYLOAD_VERSION
    )
}

pub(crate) fn read_recovery_archive(
    source: &Path,
    passphrase: &str,
) -> Result<Vec<ArchivedCapture>> {
    read_recovery_archive_bytes(read_bounded_archive(source)?, passphrase)
}

pub(crate) fn read_recovery_archive_bytes(
    mut archive: Zeroizing<Vec<u8>>,
    passphrase: &str,
) -> Result<Vec<ArchivedCapture>> {
    if archive.len() > MAX_RECOVERY_ARCHIVE_BYTES {
        return Err(CaptureError::InvalidRecoveryArchive);
    }
    let header = ArchiveHeader::parse(&archive)?;
    let key = derive_archive_key(passphrase, &header.salt)?;
    let cipher = XChaCha20Poly1305::new((&*key).into());
    let nonce = XNonce::try_from(header.nonce.as_slice())
        .map_err(|_| CaptureError::InvalidRecoveryArchive)?;
    let mut plaintext = Zeroizing::new(
        cipher
            .decrypt(
                &nonce,
                Payload {
                    msg: &archive[ARCHIVE_HEADER_LENGTH..],
                    aad: &archive[..ARCHIVE_HEADER_LENGTH],
                },
            )
            .map_err(|_| CaptureError::InvalidRecoveryArchive)?,
    );
    archive.zeroize();
    if plaintext.len()
        != usize::try_from(header.plaintext_length)
            .map_err(|_| CaptureError::InvalidRecoveryArchive)?
    {
        return Err(CaptureError::InvalidRecoveryArchive);
    }
    parse_payload(&mut plaintext, header.payload_version)
}

#[cfg(test)]
fn create_archive(captures: Vec<ArchivedCapture>, passphrase: &str) -> Result<Zeroizing<Vec<u8>>> {
    let payload_version = archive_payload_version(&captures)?;
    create_archive_with_version(captures, passphrase, payload_version)
}

fn create_archive_with_version(
    captures: Vec<ArchivedCapture>,
    passphrase: &str,
    payload_version: u8,
) -> Result<Zeroizing<Vec<u8>>> {
    let mut salt = [0_u8; ARCHIVE_SALT_LENGTH];
    let mut nonce = [0_u8; ARCHIVE_NONCE_LENGTH];
    getrandom::fill(&mut salt).map_err(|_| CaptureError::RecoveryUnavailable)?;
    getrandom::fill(&mut nonce).map_err(|_| CaptureError::RecoveryUnavailable)?;
    create_archive_with_material_version(captures, passphrase, salt, nonce, payload_version)
}

#[cfg(test)]
fn create_archive_with_material(
    captures: Vec<ArchivedCapture>,
    passphrase: &str,
    salt: [u8; ARCHIVE_SALT_LENGTH],
    nonce: [u8; ARCHIVE_NONCE_LENGTH],
) -> Result<Zeroizing<Vec<u8>>> {
    let payload_version = archive_payload_version(&captures)?;
    create_archive_with_material_version(captures, passphrase, salt, nonce, payload_version)
}

fn create_archive_with_material_version(
    captures: Vec<ArchivedCapture>,
    passphrase: &str,
    salt: [u8; ARCHIVE_SALT_LENGTH],
    nonce: [u8; ARCHIVE_NONCE_LENGTH],
    payload_version: u8,
) -> Result<Zeroizing<Vec<u8>>> {
    let payload = build_payload_with_version(captures, payload_version)?;
    let mut header = ArchiveHeader::new(salt, nonce, payload.len())?;
    header.payload_version = payload_version;
    let header_bytes = header.serialize();
    let key = derive_archive_key(passphrase, &header.salt)?;
    let cipher = XChaCha20Poly1305::new((&*key).into());
    let nonce =
        XNonce::try_from(header.nonce.as_slice()).map_err(|_| CaptureError::RecoveryUnavailable)?;
    let ciphertext = cipher
        .encrypt(
            &nonce,
            Payload {
                msg: &payload,
                aad: &header_bytes,
            },
        )
        .map_err(|_| CaptureError::RecoveryUnavailable)?;
    if u64::try_from(ciphertext.len()).map_err(|_| CaptureError::RecoveryUnavailable)?
        != header.ciphertext_length
    {
        return Err(CaptureError::RecoveryUnavailable);
    }
    let total = ARCHIVE_HEADER_LENGTH
        .checked_add(ciphertext.len())
        .ok_or(CaptureError::RecoveryUnavailable)?;
    if total > MAX_RECOVERY_ARCHIVE_BYTES {
        return Err(CaptureError::RecoveryUnavailable);
    }
    let mut archive = Zeroizing::new(Vec::new());
    archive
        .try_reserve_exact(total)
        .map_err(|_| CaptureError::RecoveryUnavailable)?;
    archive.extend_from_slice(&header_bytes);
    archive.extend_from_slice(&ciphertext);
    Ok(archive)
}

#[cfg(test)]
pub(crate) fn archive_from_payload_for_test(payload: Vec<u8>, passphrase: &str) -> Result<Vec<u8>> {
    let payload = Zeroizing::new(payload);
    let mut header = ArchiveHeader::new(
        [7_u8; ARCHIVE_SALT_LENGTH],
        [8_u8; ARCHIVE_NONCE_LENGTH],
        payload.len(),
    )?;
    header.payload_version = *payload.get(4).ok_or(CaptureError::InvalidRecoveryArchive)?;
    let header_bytes = header.serialize();
    let key = derive_archive_key(passphrase, &header.salt)?;
    let cipher = XChaCha20Poly1305::new((&*key).into());
    let nonce =
        XNonce::try_from(header.nonce.as_slice()).map_err(|_| CaptureError::RecoveryUnavailable)?;
    let ciphertext = cipher
        .encrypt(
            &nonce,
            Payload {
                msg: &payload,
                aad: &header_bytes,
            },
        )
        .map_err(|_| CaptureError::RecoveryUnavailable)?;
    let mut archive = Vec::with_capacity(ARCHIVE_HEADER_LENGTH + ciphertext.len());
    archive.extend_from_slice(&header_bytes);
    archive.extend_from_slice(&ciphertext);
    Ok(archive)
}

pub(crate) fn derive_archive_key(
    passphrase: &str,
    salt: &[u8; ARCHIVE_SALT_LENGTH],
) -> Result<Zeroizing<[u8; ARCHIVE_KEY_LENGTH]>> {
    let normalized = Zeroizing::new(passphrase.nfc().collect::<String>());
    if normalized.is_empty() || normalized.len() > MAX_RECOVERY_PASSPHRASE_BYTES {
        return Err(CaptureError::InvalidRecoveryPassphrase);
    }
    let params = Params::new(
        ARGON2_MEMORY_KIB,
        ARGON2_TIME_COST,
        ARGON2_PARALLELISM,
        Some(ARCHIVE_KEY_LENGTH),
    )
    .map_err(|_| CaptureError::RecoveryUnavailable)?;
    let argon2 = Argon2::new(Algorithm::Argon2id, Version::V0x13, params);
    let mut key = Zeroizing::new([0_u8; ARCHIVE_KEY_LENGTH]);
    argon2
        .hash_password_into(normalized.as_bytes(), salt, &mut *key)
        .map_err(|_| CaptureError::RecoveryUnavailable)?;
    Ok(key)
}

fn capture_required_payload_version(capture: &ArchivedCapture) -> Result<u8> {
    if capture.legacy_archive_v1 {
        return Ok(ANNOTATION_ARCHIVE_PAYLOAD_VERSION);
    }
    let decoded = decode_capture_payload_details(capture.payload_format, &capture.payload)
        .map_err(|_| CaptureError::RecoveryUnavailable)?;
    if decoded.envelope_version >= 6 || decoded.content_format.is_some() {
        return Ok(ARCHIVE_PAYLOAD_VERSION);
    }
    if decoded.envelope_version == 5
        || decoded.title.is_some()
        || decoded.destination.is_some()
        || decoded.client_name.is_some()
    {
        return Ok(METADATA_ARCHIVE_PAYLOAD_VERSION);
    }
    Ok(ANNOTATION_ARCHIVE_PAYLOAD_VERSION)
}

fn archive_payload_version(captures: &[ArchivedCapture]) -> Result<u8> {
    captures
        .iter()
        .try_fold(ANNOTATION_ARCHIVE_PAYLOAD_VERSION, |version, capture| {
            Ok(version.max(capture_required_payload_version(capture)?))
        })
}

#[cfg(test)]
fn build_payload(captures: Vec<ArchivedCapture>) -> Result<Zeroizing<Vec<u8>>> {
    let payload_version = archive_payload_version(&captures)?;
    build_payload_with_version(captures, payload_version)
}

fn build_payload_with_version(
    captures: Vec<ArchivedCapture>,
    payload_version: u8,
) -> Result<Zeroizing<Vec<u8>>> {
    let logical_records = captures
        .iter()
        .map(|capture| ArchiveV4LogicalRecord {
            capture_id: &capture.capture_id,
            created_at_ms: capture.created_at_ms,
            updated_at_ms: capture.updated_at_ms,
            idempotency_key: &capture.idempotency_key,
            payload: &capture.payload,
            attachments: &capture.attachments,
            annotation_intent: capture.annotation_intent.as_ref(),
        })
        .collect::<Vec<_>>();
    // This exact logical-size pass is deliberately repeated before allocation
    // even though `archive_v4_record_payload` checks the body later. A caller
    // can use the same pass before opening attachment files, and the final
    // serializer still verifies its emitted byte count below.
    let total = archive_v4_logical_payload_size(&logical_records)?;
    drop(logical_records);
    let count = u32::try_from(captures.len()).map_err(|_| CaptureError::RecoveryUnavailable)?;
    let mut payload = Zeroizing::new(Vec::new());
    payload
        .try_reserve_exact(total)
        .map_err(|_| CaptureError::RecoveryUnavailable)?;
    payload.extend_from_slice(PAYLOAD_MAGIC);
    payload.push(payload_version);
    payload.extend_from_slice(&count.to_be_bytes());
    for capture in captures {
        let capture_uuid = validated_capture_uuid(&capture.capture_id)?;
        payload.extend_from_slice(capture_uuid.as_bytes());
        payload.extend_from_slice(&capture.created_at_ms.to_be_bytes());
        payload.extend_from_slice(&capture.updated_at_ms.to_be_bytes());
        let record = archive_v4_record_payload(&capture)?;
        let record_length =
            u32::try_from(record.len()).map_err(|_| CaptureError::RecoveryUnavailable)?;
        payload.extend_from_slice(&record_length.to_be_bytes());
        payload.extend_from_slice(&record);
    }
    if payload.len() != total {
        return Err(CaptureError::RecoveryUnavailable);
    }
    Ok(payload)
}

/// Computes the exact plaintext byte length the v4 serializer will emit without
/// consuming any attachment body. It uses the production descriptor serializer
/// and all record framing, and rejects duplicate capture IDs or idempotency
/// keys across the whole archive before a receiving spool can stage anything.
pub(crate) fn archive_v4_logical_payload_size(
    records: &[ArchiveV4LogicalRecord<'_>],
) -> Result<usize> {
    let mut accumulator = ArchiveV4LogicalSizeAccumulator::new();
    for record in records {
        accumulator.push(record)?;
    }
    accumulator.finish()
}

fn parse_payload(
    payload: &mut Zeroizing<Vec<u8>>,
    payload_version: u8,
) -> Result<Vec<ArchivedCapture>> {
    if payload.len() < PAYLOAD_HEADER_LENGTH || payload[0..4] != PAYLOAD_MAGIC[..] {
        return Err(CaptureError::InvalidRecoveryArchive);
    }
    if payload[4] != payload_version {
        return Err(CaptureError::InvalidRecoveryArchive);
    }
    let count = usize::try_from(read_u32(&payload[5..9])?)
        .map_err(|_| CaptureError::InvalidRecoveryArchive)?;
    if count > MAX_RECOVERY_CAPTURE_COUNT {
        return Err(CaptureError::InvalidRecoveryArchive);
    }
    let mut captures = Vec::new();
    captures
        .try_reserve_exact(count)
        .map_err(|_| CaptureError::InvalidRecoveryArchive)?;
    let mut ids = HashSet::with_capacity(count);
    let mut idempotency_keys = HashSet::with_capacity(count);
    let mut cursor = PAYLOAD_HEADER_LENGTH;
    for _ in 0..count {
        let capture_bytes = take(payload, &mut cursor, 16)?;
        let capture_uuid =
            Uuid::from_slice(capture_bytes).map_err(|_| CaptureError::InvalidRecoveryArchive)?;
        let capture_id = capture_uuid.to_string();
        let _ = validated_capture_uuid(&capture_id)?;
        if !ids.insert(capture_id.clone()) {
            return Err(CaptureError::InvalidRecoveryArchive);
        }
        let created_at_ms = i64::from_be_bytes(
            take(payload, &mut cursor, 8)?
                .try_into()
                .map_err(|_| CaptureError::InvalidRecoveryArchive)?,
        );
        validate_archive_timestamp(created_at_ms)?;
        let updated_at_ms = i64::from_be_bytes(
            take(payload, &mut cursor, 8)?
                .try_into()
                .map_err(|_| CaptureError::InvalidRecoveryArchive)?,
        );
        validate_archive_timestamp(updated_at_ms)?;
        if updated_at_ms < created_at_ms {
            return Err(CaptureError::InvalidRecoveryArchive);
        }
        let record_length = usize::try_from(u32::from_be_bytes(
            take(payload, &mut cursor, 4)?
                .try_into()
                .map_err(|_| CaptureError::InvalidRecoveryArchive)?,
        ))
        .map_err(|_| CaptureError::InvalidRecoveryArchive)?;
        let max_record_length = match payload_version {
            LEGACY_ARCHIVE_PAYLOAD_VERSION => MAX_CAPTURE_BYTES,
            PREVIOUS_LEGACY_ARCHIVE_PAYLOAD_VERSION => MAX_CAPTURE_ENVELOPE_BYTES + 2,
            PREVIOUS_ARCHIVE_PAYLOAD_VERSION => {
                MAX_CAPTURE_ENVELOPE_BYTES + 2 + 2 + MAX_ARCHIVE_IDEMPOTENCY_KEY_BYTES
            }
            PREVIOUS_ATTACHMENT_ARCHIVE_PAYLOAD_VERSION
            | ANNOTATION_ARCHIVE_PAYLOAD_VERSION
            | METADATA_ARCHIVE_PAYLOAD_VERSION
            | ARCHIVE_PAYLOAD_VERSION => MAX_ARCHIVE_PLAINTEXT_BYTES,
            _ => return Err(CaptureError::InvalidRecoveryArchive),
        };
        if record_length > max_record_length {
            return Err(CaptureError::InvalidRecoveryArchive);
        }
        let record = take(payload, &mut cursor, record_length)?;
        let (
            text,
            capture_payload,
            payload_format,
            append_intent,
            idempotency_key,
            legacy_archive_v1,
            attachments,
            annotation_intent,
        ) = if payload_version == LEGACY_ARCHIVE_PAYLOAD_VERSION {
            let text =
                std::str::from_utf8(record).map_err(|_| CaptureError::InvalidRecoveryArchive)?;
            let text = Zeroizing::new(text.to_owned());
            (
                text,
                Zeroizing::new(record.to_vec()),
                PayloadFormat::LegacyBareText,
                ArchivedAppendIntent::None,
                Zeroizing::new(legacy_archive_idempotency_key(&capture_id)),
                true,
                Vec::new(),
                None,
            )
        } else if payload_version == PREVIOUS_LEGACY_ARCHIVE_PAYLOAD_VERSION {
            let (format_tag, state_tag) = (
                *record.first().ok_or(CaptureError::InvalidRecoveryArchive)?,
                *record.get(1).ok_or(CaptureError::InvalidRecoveryArchive)?,
            );
            let payload_format = PayloadFormat::from_archive_tag(format_tag)?;
            let append_intent = ArchivedAppendIntent::from_archive_tag(state_tag)?;
            let capture_payload = Zeroizing::new(record[2..].to_vec());
            let (text, browser_selection, source_observation) =
                decode_recovery_capture_payload(payload_format, &capture_payload)?;
            // V2 never archived the browser request ID, so there is no honest
            // way to reconstruct `browser:<requestId>` for retry identity.
            // Fail closed instead of importing a browser record under a
            // synthetic key that could later permit a duplicate capture.
            if browser_selection.is_some() || source_observation.is_some() {
                return Err(CaptureError::InvalidRecoveryArchive);
            }
            validate_archive_append_intent(
                append_intent,
                browser_selection.as_ref(),
                source_observation.as_ref(),
            )?;
            (
                Zeroizing::new(text),
                capture_payload,
                payload_format,
                append_intent,
                Zeroizing::new(legacy_archive_idempotency_key(&capture_id)),
                false,
                Vec::new(),
                None,
            )
        } else if payload_version == PREVIOUS_ARCHIVE_PAYLOAD_VERSION {
            let (format_tag, state_tag) = (
                *record.first().ok_or(CaptureError::InvalidRecoveryArchive)?,
                *record.get(1).ok_or(CaptureError::InvalidRecoveryArchive)?,
            );
            let payload_format = PayloadFormat::from_archive_tag(format_tag)?;
            let append_intent = ArchivedAppendIntent::from_archive_tag(state_tag)?;
            let key_length = usize::from(u16::from_be_bytes(
                record
                    .get(2..4)
                    .ok_or(CaptureError::InvalidRecoveryArchive)?
                    .try_into()
                    .map_err(|_| CaptureError::InvalidRecoveryArchive)?,
            ));
            if key_length == 0 || key_length > MAX_ARCHIVE_IDEMPOTENCY_KEY_BYTES {
                return Err(CaptureError::InvalidRecoveryArchive);
            }
            let key_end = 4_usize
                .checked_add(key_length)
                .ok_or(CaptureError::InvalidRecoveryArchive)?;
            let idempotency_key = std::str::from_utf8(
                record
                    .get(4..key_end)
                    .ok_or(CaptureError::InvalidRecoveryArchive)?,
            )
            .map_err(|_| CaptureError::InvalidRecoveryArchive)?;
            validate_archive_idempotency_key(idempotency_key)?;
            let capture_payload = Zeroizing::new(
                record
                    .get(key_end..)
                    .ok_or(CaptureError::InvalidRecoveryArchive)?
                    .to_vec(),
            );
            let (text, browser_selection, source_observation) =
                decode_recovery_capture_payload(payload_format, &capture_payload)?;
            validate_archive_append_intent(
                append_intent,
                browser_selection.as_ref(),
                source_observation.as_ref(),
            )?;
            (
                Zeroizing::new(text),
                capture_payload,
                payload_format,
                append_intent,
                Zeroizing::new(idempotency_key.to_owned()),
                false,
                Vec::new(),
                None,
            )
        } else {
            let parsed = parse_v4_record(record, &capture_id, payload_version)?;
            (
                parsed.text,
                parsed.capture_payload,
                parsed.payload_format,
                parsed.append_intent,
                parsed.idempotency_key,
                false,
                parsed.attachments,
                parsed.annotation_intent,
            )
        };
        // `idempotency_key` remains a global identity as well as a per-capture
        // field. Reject a wholly authenticated archive that gives two records
        // the same replay key before returning any parsed capture to import.
        // This includes v1/v2 synthesized `compass:<capture-id>` keys.
        if !idempotency_keys.insert(idempotency_key.to_string()) {
            return Err(CaptureError::InvalidRecoveryArchive);
        }
        captures.push(ArchivedCapture {
            capture_id,
            created_at_ms,
            updated_at_ms,
            idempotency_key,
            text,
            payload: capture_payload,
            payload_format,
            append_intent,
            legacy_archive_v1,
            attachments,
            annotation_intent,
        });
    }
    if cursor != payload.len() {
        return Err(CaptureError::InvalidRecoveryArchive);
    }
    Ok(captures)
}

struct ParsedV4Record {
    text: Zeroizing<String>,
    capture_payload: Zeroizing<Vec<u8>>,
    payload_format: PayloadFormat,
    append_intent: ArchivedAppendIntent,
    idempotency_key: Zeroizing<String>,
    attachments: Vec<ArchivedAttachment>,
    annotation_intent: Option<ArchivedAnnotationIntent>,
}

fn archive_v4_record_payload(capture: &ArchivedCapture) -> Result<Zeroizing<Vec<u8>>> {
    if capture.legacy_archive_v1 || capture.payload.len() > MAX_CAPTURE_ENVELOPE_BYTES {
        return Err(CaptureError::RecoveryUnavailable);
    }
    let decoded = decode_capture_payload_details(capture.payload_format, &capture.payload)
        .map_err(|_| CaptureError::RecoveryUnavailable)?;
    if decoded.text != capture.text.as_str() {
        return Err(CaptureError::RecoveryUnavailable);
    }
    if matches!(
        capture.append_intent,
        ArchivedAppendIntent::Pending | ArchivedAppendIntent::Acknowledged
    ) != (decoded
        .browser_selection
        .as_ref()
        .map(|selection| selection.action)
        == Some(crate::capture::BrowserCaptureAction::AppendToDraft)
        || decoded
            .source_observation
            .as_ref()
            .is_some_and(crate::capture::SourceObservationCapture::appends_to_draft))
    {
        return Err(CaptureError::RecoveryUnavailable);
    }
    let envelope_attachments = decoded
        .attachment_capture
        .as_ref()
        .map(|attachment_capture| attachment_capture.attachments.as_slice())
        .unwrap_or(&[]);
    if envelope_attachments.len() != capture.attachments.len()
        || envelope_attachments
            .iter()
            .zip(&capture.attachments)
            .any(|(descriptor, attachment)| descriptor != &attachment.descriptor)
    {
        return Err(CaptureError::RecoveryUnavailable);
    }
    if let Some(intent) = capture.annotation_intent.as_ref() {
        validate_archived_annotation_intent(&capture.capture_id, intent)
            .map_err(|_| CaptureError::RecoveryUnavailable)?;
        if decoded
            .attachment_capture
            .as_ref()
            .map(|attachment| attachment.kind)
            != Some(crate::capture::CaptureEnvelopeKind::Screenshot)
        {
            return Err(CaptureError::RecoveryUnavailable);
        }
    }
    let expected_size = archive_v4_logical_record_size(&ArchiveV4LogicalRecord {
        capture_id: &capture.capture_id,
        created_at_ms: capture.created_at_ms,
        updated_at_ms: capture.updated_at_ms,
        idempotency_key: &capture.idempotency_key,
        payload: &capture.payload,
        attachments: &capture.attachments,
        annotation_intent: capture.annotation_intent.as_ref(),
    })
    .map_err(|_| CaptureError::RecoveryUnavailable)?;
    let key_length = u16::try_from(capture.idempotency_key.len())
        .map_err(|_| CaptureError::RecoveryUnavailable)?;
    let payload_length =
        u32::try_from(capture.payload.len()).map_err(|_| CaptureError::RecoveryUnavailable)?;
    let attachment_count =
        u16::try_from(capture.attachments.len()).map_err(|_| CaptureError::RecoveryUnavailable)?;
    let mut record = Zeroizing::new(Vec::new());
    record
        .try_reserve_exact(expected_size)
        .map_err(|_| CaptureError::RecoveryUnavailable)?;
    record.extend_from_slice(&[
        capture.payload_format.archive_tag(),
        capture.append_intent.archive_tag(),
    ]);
    record.extend_from_slice(&key_length.to_be_bytes());
    record.extend_from_slice(capture.idempotency_key.as_bytes());
    record.extend_from_slice(&payload_length.to_be_bytes());
    record.extend_from_slice(&capture.payload);
    record.extend_from_slice(&attachment_count.to_be_bytes());
    let mut ids = HashSet::with_capacity(capture.attachments.len());
    for attachment in &capture.attachments {
        validate_archived_attachment(attachment).map_err(|_| CaptureError::RecoveryUnavailable)?;
        if !ids.insert(attachment.descriptor.attachment_id.as_str()) {
            return Err(CaptureError::RecoveryUnavailable);
        }
        let descriptor = Zeroizing::new(
            serde_json::to_vec(&attachment.descriptor)
                .map_err(|_| CaptureError::RecoveryUnavailable)?,
        );
        if descriptor.len() > MAX_ARCHIVE_ATTACHMENT_DESCRIPTOR_BYTES {
            return Err(CaptureError::RecoveryUnavailable);
        }
        let descriptor_length =
            u32::try_from(descriptor.len()).map_err(|_| CaptureError::RecoveryUnavailable)?;
        let byte_length =
            u64::try_from(attachment.bytes.len()).map_err(|_| CaptureError::RecoveryUnavailable)?;
        record.extend_from_slice(&descriptor_length.to_be_bytes());
        record.extend_from_slice(&descriptor);
        record.extend_from_slice(&byte_length.to_be_bytes());
        record.extend_from_slice(&attachment.bytes);
    }
    match capture.annotation_intent.as_ref() {
        None => record.push(0),
        Some(intent) => {
            let intent_uuid = validated_capture_uuid(&intent.intent_id)
                .map_err(|_| CaptureError::RecoveryUnavailable)?;
            let parent_uuid = validated_capture_uuid(&intent.parent_capture_id)
                .map_err(|_| CaptureError::RecoveryUnavailable)?;
            let draft = intent.draft.as_ref().map_or("", |draft| draft.as_str());
            let draft_length =
                u32::try_from(draft.len()).map_err(|_| CaptureError::RecoveryUnavailable)?;
            record.push(intent.mode.archive_tag());
            record.extend_from_slice(intent_uuid.as_bytes());
            record.extend_from_slice(parent_uuid.as_bytes());
            record.extend_from_slice(&intent.created_at_ms.to_be_bytes());
            record.extend_from_slice(&intent.updated_at_ms.to_be_bytes());
            record.extend_from_slice(&draft_length.to_be_bytes());
            record.extend_from_slice(draft.as_bytes());
        }
    }
    if record.len() != expected_size {
        return Err(CaptureError::RecoveryUnavailable);
    }
    Ok(record)
}

fn parse_v4_record(record: &[u8], capture_id: &str, payload_version: u8) -> Result<ParsedV4Record> {
    let has_annotation_intent = payload_version >= ANNOTATION_ARCHIVE_PAYLOAD_VERSION;
    let mut cursor = 0_usize;
    let format_tag = *take(record, &mut cursor, 1)?
        .first()
        .ok_or(CaptureError::InvalidRecoveryArchive)?;
    let state_tag = *take(record, &mut cursor, 1)?
        .first()
        .ok_or(CaptureError::InvalidRecoveryArchive)?;
    let payload_format = PayloadFormat::from_archive_tag(format_tag)?;
    let append_intent = ArchivedAppendIntent::from_archive_tag(state_tag)?;
    let key_length = usize::from(u16::from_be_bytes(
        take(record, &mut cursor, 2)?
            .try_into()
            .map_err(|_| CaptureError::InvalidRecoveryArchive)?,
    ));
    if key_length == 0 || key_length > MAX_ARCHIVE_IDEMPOTENCY_KEY_BYTES {
        return Err(CaptureError::InvalidRecoveryArchive);
    }
    let idempotency_key = std::str::from_utf8(take(record, &mut cursor, key_length)?)
        .map_err(|_| CaptureError::InvalidRecoveryArchive)?;
    validate_archive_idempotency_key(idempotency_key)?;
    let payload_length = usize::try_from(u32::from_be_bytes(
        take(record, &mut cursor, 4)?
            .try_into()
            .map_err(|_| CaptureError::InvalidRecoveryArchive)?,
    ))
    .map_err(|_| CaptureError::InvalidRecoveryArchive)?;
    if payload_length > MAX_CAPTURE_ENVELOPE_BYTES {
        return Err(CaptureError::InvalidRecoveryArchive);
    }
    let capture_payload = Zeroizing::new(take(record, &mut cursor, payload_length)?.to_vec());
    let attachment_count = usize::from(u16::from_be_bytes(
        take(record, &mut cursor, 2)?
            .try_into()
            .map_err(|_| CaptureError::InvalidRecoveryArchive)?,
    ));
    if attachment_count > MAX_CAPTURE_ATTACHMENTS {
        return Err(CaptureError::InvalidRecoveryArchive);
    }
    let mut attachments = Vec::new();
    attachments
        .try_reserve_exact(attachment_count)
        .map_err(|_| CaptureError::InvalidRecoveryArchive)?;
    let mut attachment_ids = HashSet::with_capacity(attachment_count);
    for _ in 0..attachment_count {
        let descriptor_length = usize::try_from(u32::from_be_bytes(
            take(record, &mut cursor, 4)?
                .try_into()
                .map_err(|_| CaptureError::InvalidRecoveryArchive)?,
        ))
        .map_err(|_| CaptureError::InvalidRecoveryArchive)?;
        if descriptor_length == 0 || descriptor_length > MAX_ARCHIVE_ATTACHMENT_DESCRIPTOR_BYTES {
            return Err(CaptureError::InvalidRecoveryArchive);
        }
        let descriptor: AttachmentDescriptor =
            serde_json::from_slice(take(record, &mut cursor, descriptor_length)?)
                .map_err(|_| CaptureError::InvalidRecoveryArchive)?;
        validate_attachment_descriptor(&descriptor)
            .map_err(|_| CaptureError::InvalidRecoveryArchive)?;
        if !attachment_ids.insert(descriptor.attachment_id.clone()) {
            return Err(CaptureError::InvalidRecoveryArchive);
        }
        let byte_length = usize::try_from(read_u64(take(record, &mut cursor, 8)?)?)
            .map_err(|_| CaptureError::InvalidRecoveryArchive)?;
        if u64::try_from(byte_length).ok() != Some(descriptor.expected_size) {
            return Err(CaptureError::InvalidRecoveryArchive);
        }
        let bytes = Zeroizing::new(take(record, &mut cursor, byte_length)?.to_vec());
        let attachment = ArchivedAttachment { descriptor, bytes };
        validate_archived_attachment(&attachment)?;
        attachments.push(attachment);
    }
    let annotation_intent = if has_annotation_intent {
        parse_archived_annotation_intent(record, &mut cursor, capture_id)?
    } else {
        None
    };
    if cursor != record.len() {
        return Err(CaptureError::InvalidRecoveryArchive);
    }
    let decoded = decode_capture_payload_details(payload_format, &capture_payload)
        .map_err(|_| CaptureError::InvalidRecoveryArchive)?;
    if payload_version < METADATA_ARCHIVE_PAYLOAD_VERSION
        && (decoded.envelope_version >= 5
            || decoded.title.is_some()
            || decoded.destination.is_some()
            || decoded.client_name.is_some()
            || decoded.content_format.is_some())
    {
        return Err(CaptureError::InvalidRecoveryArchive);
    }
    if payload_version < ARCHIVE_PAYLOAD_VERSION
        && (decoded.envelope_version >= 6 || decoded.content_format.is_some())
    {
        return Err(CaptureError::InvalidRecoveryArchive);
    }
    validate_archive_append_intent(
        append_intent,
        decoded.browser_selection.as_ref(),
        decoded.source_observation.as_ref(),
    )?;
    let envelope_attachments = decoded
        .attachment_capture
        .as_ref()
        .map(|attachment_capture| attachment_capture.attachments.as_slice())
        .unwrap_or(&[]);
    if envelope_attachments.len() != attachments.len()
        || envelope_attachments
            .iter()
            .zip(&attachments)
            .any(|(descriptor, attachment)| descriptor != &attachment.descriptor)
    {
        return Err(CaptureError::InvalidRecoveryArchive);
    }
    if annotation_intent.is_some()
        && decoded
            .attachment_capture
            .as_ref()
            .map(|attachment| attachment.kind)
            != Some(crate::capture::CaptureEnvelopeKind::Screenshot)
    {
        return Err(CaptureError::InvalidRecoveryArchive);
    }
    let _ = validated_capture_uuid(capture_id)?;
    Ok(ParsedV4Record {
        text: Zeroizing::new(decoded.text),
        capture_payload,
        payload_format,
        append_intent,
        idempotency_key: Zeroizing::new(idempotency_key.to_owned()),
        attachments,
        annotation_intent,
    })
}

fn archive_v4_logical_record_size(record: &ArchiveV4LogicalRecord<'_>) -> Result<usize> {
    if record.payload.len() > MAX_CAPTURE_ENVELOPE_BYTES {
        return Err(CaptureError::InvalidRecoveryArchive);
    }
    validate_archive_idempotency_key(record.idempotency_key)?;
    let attachment_count = u16::try_from(record.attachments.len())
        .map_err(|_| CaptureError::InvalidRecoveryArchive)?;
    if usize::from(attachment_count) > MAX_CAPTURE_ATTACHMENTS {
        return Err(CaptureError::InvalidRecoveryArchive);
    }
    let key_length = u16::try_from(record.idempotency_key.len())
        .map_err(|_| CaptureError::InvalidRecoveryArchive)?;
    let payload_length =
        u32::try_from(record.payload.len()).map_err(|_| CaptureError::InvalidRecoveryArchive)?;
    let mut total = 1_usize
        .checked_add(1)
        .and_then(|value| value.checked_add(2))
        .and_then(|value| value.checked_add(usize::from(key_length)))
        .and_then(|value| value.checked_add(4))
        .and_then(|value| value.checked_add(usize::try_from(payload_length).ok()?))
        .and_then(|value| value.checked_add(2))
        .ok_or(CaptureError::InvalidRecoveryArchive)?;
    let mut attachment_ids = HashSet::with_capacity(record.attachments.len());
    for attachment in record.attachments {
        validate_attachment_descriptor(&attachment.descriptor)?;
        if !attachment_ids.insert(attachment.descriptor.attachment_id.as_str()) {
            return Err(CaptureError::InvalidRecoveryArchive);
        }
        let descriptor = Zeroizing::new(
            serde_json::to_vec(&attachment.descriptor)
                .map_err(|_| CaptureError::InvalidRecoveryArchive)?,
        );
        if descriptor.len() > MAX_ARCHIVE_ATTACHMENT_DESCRIPTOR_BYTES {
            return Err(CaptureError::InvalidRecoveryArchive);
        }
        let expected_size = usize::try_from(attachment.descriptor.expected_size)
            .map_err(|_| CaptureError::InvalidRecoveryArchive)?;
        total = total
            .checked_add(4)
            .and_then(|value| value.checked_add(descriptor.len()))
            .and_then(|value| value.checked_add(8))
            .and_then(|value| value.checked_add(expected_size))
            .ok_or(CaptureError::InvalidRecoveryArchive)?;
    }
    total = total
        .checked_add(annotation_intent_archive_size(
            record.capture_id,
            record.annotation_intent,
        )?)
        .ok_or(CaptureError::InvalidRecoveryArchive)?;
    Ok(total)
}

fn annotation_intent_archive_size(
    capture_id: &str,
    intent: Option<&ArchivedAnnotationIntent>,
) -> Result<usize> {
    let Some(intent) = intent else {
        return Ok(1);
    };
    validate_archived_annotation_intent(capture_id, intent)?;
    let draft_length = intent.draft.as_ref().map_or(0, |draft| draft.len());
    1_usize
        .checked_add(16)
        .and_then(|value| value.checked_add(16))
        .and_then(|value| value.checked_add(8))
        .and_then(|value| value.checked_add(8))
        .and_then(|value| value.checked_add(4))
        .and_then(|value| value.checked_add(draft_length))
        .ok_or(CaptureError::InvalidRecoveryArchive)
}

fn validate_archived_annotation_intent(
    capture_id: &str,
    intent: &ArchivedAnnotationIntent,
) -> Result<()> {
    if intent.parent_capture_id != capture_id {
        return Err(CaptureError::InvalidRecoveryArchive);
    }
    let _ = validated_capture_uuid(&intent.parent_capture_id)?;
    let _ = validated_capture_uuid(&intent.intent_id)?;
    validate_archive_timestamp(intent.created_at_ms)?;
    validate_archive_timestamp(intent.updated_at_ms)?;
    if intent.updated_at_ms < intent.created_at_ms {
        return Err(CaptureError::InvalidRecoveryArchive);
    }
    match (intent.mode, intent.draft.as_ref()) {
        (ArchivedAnnotationIntentMode::Write, Some(draft))
            if draft.len() <= MAX_CAPTURE_BYTES && !draft.contains('\0') => {}
        (ArchivedAnnotationIntentMode::Speak, None) => {}
        _ => return Err(CaptureError::InvalidRecoveryArchive),
    }
    Ok(())
}

fn parse_archived_annotation_intent(
    record: &[u8],
    cursor: &mut usize,
    capture_id: &str,
) -> Result<Option<ArchivedAnnotationIntent>> {
    let mode_tag = *take(record, cursor, 1)?
        .first()
        .ok_or(CaptureError::InvalidRecoveryArchive)?;
    if mode_tag == 0 {
        return Ok(None);
    }
    let mode = ArchivedAnnotationIntentMode::from_archive_tag(mode_tag)?;
    let intent_id = Uuid::from_slice(take(record, cursor, 16)?)
        .map_err(|_| CaptureError::InvalidRecoveryArchive)?
        .to_string();
    let parent_capture_id = Uuid::from_slice(take(record, cursor, 16)?)
        .map_err(|_| CaptureError::InvalidRecoveryArchive)?
        .to_string();
    let created_at_ms = i64::from_be_bytes(
        take(record, cursor, 8)?
            .try_into()
            .map_err(|_| CaptureError::InvalidRecoveryArchive)?,
    );
    let updated_at_ms = i64::from_be_bytes(
        take(record, cursor, 8)?
            .try_into()
            .map_err(|_| CaptureError::InvalidRecoveryArchive)?,
    );
    let draft_length = usize::try_from(read_u32(take(record, cursor, 4)?)?)
        .map_err(|_| CaptureError::InvalidRecoveryArchive)?;
    if draft_length > MAX_CAPTURE_BYTES {
        return Err(CaptureError::InvalidRecoveryArchive);
    }
    let draft = std::str::from_utf8(take(record, cursor, draft_length)?)
        .map_err(|_| CaptureError::InvalidRecoveryArchive)?;
    let intent = ArchivedAnnotationIntent {
        parent_capture_id,
        intent_id,
        mode,
        created_at_ms,
        updated_at_ms,
        draft: match mode {
            ArchivedAnnotationIntentMode::Write => Some(Zeroizing::new(draft.to_owned())),
            ArchivedAnnotationIntentMode::Speak if draft.is_empty() => None,
            ArchivedAnnotationIntentMode::Speak => {
                return Err(CaptureError::InvalidRecoveryArchive);
            }
        },
    };
    validate_archived_annotation_intent(capture_id, &intent)?;
    Ok(Some(intent))
}

fn validate_archive_record_header(
    capture_id: &str,
    created_at_ms: i64,
    updated_at_ms: i64,
) -> Result<()> {
    let _ = validated_capture_uuid(capture_id)?;
    validate_archive_timestamp(created_at_ms)?;
    validate_archive_timestamp(updated_at_ms)?;
    if updated_at_ms < created_at_ms {
        return Err(CaptureError::InvalidRecoveryArchive);
    }
    Ok(())
}

fn validate_archived_attachment(attachment: &ArchivedAttachment) -> Result<()> {
    use sha2::{Digest, Sha256};

    validate_attachment_descriptor(&attachment.descriptor)?;
    if u64::try_from(attachment.bytes.len()).ok() != Some(attachment.descriptor.expected_size) {
        return Err(CaptureError::InvalidRecoveryArchive);
    }
    let digest = Sha256::digest(&*attachment.bytes);
    let actual = digest
        .iter()
        .map(|byte| format!("{byte:02x}"))
        .collect::<String>();
    if actual != attachment.descriptor.sha256 {
        return Err(CaptureError::InvalidRecoveryArchive);
    }
    Ok(())
}

/// v1--v3 archives intentionally contain no attachment file material. An
/// authenticated inner-v2 envelope is therefore still unimportable until an
/// attachment-aware archive version exists. Perform this validation during
/// archive parsing, before the receiving spool opens a write transaction.
fn decode_recovery_capture_payload(
    payload_format: PayloadFormat,
    capture_payload: &[u8],
) -> Result<(
    String,
    Option<crate::capture::BrowserSelectionCapture>,
    Option<crate::capture::SourceObservationCapture>,
)> {
    let decoded = decode_capture_payload_details(payload_format, capture_payload)
        .map_err(|_| CaptureError::InvalidRecoveryArchive)?;
    if decoded.attachment_capture.is_some()
        || decoded.envelope_version >= 5
        || decoded.title.is_some()
        || decoded.destination.is_some()
        || decoded.client_name.is_some()
        || decoded.content_format.is_some()
    {
        return Err(CaptureError::InvalidRecoveryArchive);
    }
    Ok((
        decoded.text,
        decoded.browser_selection,
        decoded.source_observation,
    ))
}

fn legacy_archive_idempotency_key(capture_id: &str) -> String {
    // The compass namespace is a persisted format: keys already stored in
    // spools and recovery archives, and archives written for rollback to
    // an earlier build, use it. Keep generating and accepting it verbatim.
    format!("compass:{capture_id}")
}

fn validate_archive_idempotency_key(idempotency_key: &str) -> Result<()> {
    if idempotency_key.is_empty()
        || idempotency_key.len() > MAX_ARCHIVE_IDEMPOTENCY_KEY_BYTES
        || idempotency_key.contains('\0')
    {
        return Err(CaptureError::InvalidRecoveryArchive);
    }
    let Some((namespace, request_id)) = idempotency_key.split_once(':') else {
        return Err(CaptureError::InvalidRecoveryArchive);
    };
    if !matches!(namespace, "compass" | "browser")
        || request_id.contains(':')
        || Uuid::parse_str(request_id).is_err()
    {
        return Err(CaptureError::InvalidRecoveryArchive);
    }
    Ok(())
}

fn validate_archive_append_intent(
    append_intent: ArchivedAppendIntent,
    browser_selection: Option<&crate::capture::BrowserSelectionCapture>,
    source_observation: Option<&crate::capture::SourceObservationCapture>,
) -> Result<()> {
    if matches!(
        append_intent,
        ArchivedAppendIntent::Pending | ArchivedAppendIntent::Acknowledged
    ) != (browser_selection.map(|selection| selection.action)
        == Some(crate::capture::BrowserCaptureAction::AppendToDraft)
        || source_observation
            .is_some_and(crate::capture::SourceObservationCapture::appends_to_draft))
    {
        return Err(CaptureError::InvalidRecoveryArchive);
    }
    Ok(())
}

fn validated_capture_uuid(capture_id: &str) -> Result<Uuid> {
    let uuid = Uuid::parse_str(capture_id).map_err(|_| CaptureError::InvalidRecoveryArchive)?;
    if uuid.to_string() != capture_id
        || uuid.get_variant() != Variant::RFC4122
        || uuid.get_version_num() != 7
    {
        return Err(CaptureError::InvalidRecoveryArchive);
    }
    Ok(uuid)
}

fn validate_archive_timestamp(timestamp: i64) -> Result<()> {
    if timestamp < 0 {
        return Err(CaptureError::InvalidRecoveryArchive);
    }
    Ok(())
}

fn take<'a>(bytes: &'a [u8], cursor: &mut usize, length: usize) -> Result<&'a [u8]> {
    let end = cursor
        .checked_add(length)
        .ok_or(CaptureError::InvalidRecoveryArchive)?;
    let value = bytes
        .get(*cursor..end)
        .ok_or(CaptureError::InvalidRecoveryArchive)?;
    *cursor = end;
    Ok(value)
}

fn read_u32(bytes: &[u8]) -> Result<u32> {
    let array: [u8; 4] = bytes
        .try_into()
        .map_err(|_| CaptureError::InvalidRecoveryArchive)?;
    Ok(u32::from_be_bytes(array))
}

fn read_u64(bytes: &[u8]) -> Result<u64> {
    let array: [u8; 8] = bytes
        .try_into()
        .map_err(|_| CaptureError::InvalidRecoveryArchive)?;
    Ok(u64::from_be_bytes(array))
}

fn read_bounded_archive(source: &Path) -> Result<Zeroizing<Vec<u8>>> {
    let file = File::open(source).map_err(|_| CaptureError::InvalidRecoveryArchive)?;
    let metadata = file
        .metadata()
        .map_err(|_| CaptureError::InvalidRecoveryArchive)?;
    if metadata.len()
        > u64::try_from(MAX_RECOVERY_ARCHIVE_BYTES)
            .map_err(|_| CaptureError::InvalidRecoveryArchive)?
    {
        return Err(CaptureError::InvalidRecoveryArchive);
    }
    let capacity =
        usize::try_from(metadata.len()).map_err(|_| CaptureError::InvalidRecoveryArchive)?;
    let mut bytes = Zeroizing::new(Vec::new());
    bytes
        .try_reserve_exact(capacity)
        .map_err(|_| CaptureError::InvalidRecoveryArchive)?;
    let mut reader = file.take(
        u64::try_from(MAX_RECOVERY_ARCHIVE_BYTES)
            .map_err(|_| CaptureError::InvalidRecoveryArchive)?
            .checked_add(1)
            .ok_or(CaptureError::InvalidRecoveryArchive)?,
    );
    reader
        .read_to_end(&mut bytes)
        .map_err(|_| CaptureError::InvalidRecoveryArchive)?;
    if bytes.len() > MAX_RECOVERY_ARCHIVE_BYTES {
        return Err(CaptureError::InvalidRecoveryArchive);
    }
    Ok(bytes)
}

fn publish_archive(destination: &Path, archive: &[u8]) -> Result<()> {
    if archive.len() > MAX_RECOVERY_ARCHIVE_BYTES
        || destination
            .try_exists()
            .map_err(|_| CaptureError::RecoveryPublicationFailed)?
    {
        return Err(CaptureError::RecoveryPublicationFailed);
    }
    let parent_path = destination
        .parent()
        .filter(|path| !path.as_os_str().is_empty())
        .ok_or(CaptureError::RecoveryPublicationFailed)?;
    let destination_name = destination
        .file_name()
        .filter(|name| !name.is_empty())
        .ok_or(CaptureError::RecoveryPublicationFailed)?;

    #[cfg(target_os = "linux")]
    {
        publish_archive_linux(archive, parent_path, destination_name)
    }
    #[cfg(windows)]
    {
        publish_archive_windows(archive, parent_path, destination_name)
    }
    #[cfg(all(unix, not(target_os = "linux")))]
    {
        // Other Unix targets deliberately remain unsupported until a reviewed
        // no-replace publication primitive is available for that platform.
        Err(CaptureError::RecoveryPublicationFailed)
    }
    #[cfg(not(any(unix, windows)))]
    {
        Err(CaptureError::RecoveryPublicationFailed)
    }
}

#[cfg(target_os = "linux")]
fn publish_archive_linux(
    archive: &[u8],
    parent_path: &Path,
    destination_name: &OsStr,
) -> Result<()> {
    let parent = File::open(parent_path).map_err(|_| CaptureError::RecoveryPublicationFailed)?;
    let (temporary_name, temporary_file) = create_private_temporary_file_linux(&parent)?;
    let temporary_path = parent_path.join(&temporary_name);
    let mut temporary_file = Some(temporary_file);
    let result = (|| {
        let file = temporary_file
            .as_mut()
            .ok_or(CaptureError::RecoveryPublicationFailed)?;
        file.write_all(archive)
            .map_err(|_| CaptureError::RecoveryPublicationFailed)?;
        file.sync_all()
            .map_err(|_| CaptureError::RecoveryPublicationFailed)?;
        drop(temporary_file.take());
        publish_no_replace_linux(&parent, &temporary_name, destination_name)?;
        sync_parent_directory_linux(&parent)?;
        Ok(())
    })();
    if result.is_err() {
        drop(temporary_file.take());
        // This is the exact, freshly-created temporary file. No user-selected or
        // existing destination is ever removed on an export failure.
        let _ = fs::remove_file(&temporary_path);
    }
    result
}

#[cfg(windows)]
fn publish_archive_windows(
    archive: &[u8],
    parent_path: &Path,
    destination_name: &OsStr,
) -> Result<()> {
    // Windows cannot open a directory through std::fs::File::open. Keep the
    // validated parent path as the publication authority for this platform.
    let (temporary_name, temporary_file) = create_private_temporary_file_windows(parent_path)?;
    let temporary_path = parent_path.join(&temporary_name);
    let mut temporary_file = Some(temporary_file);
    let result = (|| {
        let file = temporary_file
            .as_mut()
            .ok_or(CaptureError::RecoveryPublicationFailed)?;
        file.write_all(archive)
            .map_err(|_| CaptureError::RecoveryPublicationFailed)?;
        file.sync_all()
            .map_err(|_| CaptureError::RecoveryPublicationFailed)?;
        drop(temporary_file.take());
        publish_no_replace_windows(parent_path, &temporary_name, destination_name)
    })();
    if result.is_err() {
        drop(temporary_file.take());
        // This is the exact, freshly-created temporary file. No user-selected or
        // existing destination is ever removed on an export failure.
        let _ = fs::remove_file(&temporary_path);
    }
    result
}

fn temporary_name() -> Result<OsString> {
    let mut random = [0_u8; 16];
    getrandom::fill(&mut random).map_err(|_| CaptureError::RecoveryPublicationFailed)?;
    let mut name = OsString::from(".pandatask-capture-recovery-");
    for byte in random {
        name.push(format!("{byte:02x}"));
    }
    name.push(".tmp");
    Ok(name)
}

#[cfg(target_os = "linux")]
fn create_private_temporary_file_linux(parent: &File) -> Result<(OsString, File)> {
    use rustix::fs::{Mode, OFlags, openat};

    for _ in 0..16 {
        let name = temporary_name()?;
        match openat(
            parent,
            &name,
            OFlags::CREATE | OFlags::EXCL | OFlags::WRONLY | OFlags::CLOEXEC | OFlags::NOFOLLOW,
            Mode::from_bits_truncate(0o600),
        ) {
            Ok(file) => return Ok((name, File::from(file))),
            Err(error) if error == rustix::io::Errno::EXIST => continue,
            Err(_) => return Err(CaptureError::RecoveryPublicationFailed),
        }
    }
    Err(CaptureError::RecoveryPublicationFailed)
}

#[cfg(windows)]
fn create_private_temporary_file_windows(parent_path: &Path) -> Result<(OsString, File)> {
    for _ in 0..16 {
        let name = temporary_name()?;
        let path = parent_path.join(&name);
        match OpenOptions::new().create_new(true).write(true).open(path) {
            Ok(file) => return Ok((name, file)),
            Err(error) if error.kind() == std::io::ErrorKind::AlreadyExists => continue,
            Err(_) => return Err(CaptureError::RecoveryPublicationFailed),
        }
    }
    Err(CaptureError::RecoveryPublicationFailed)
}

#[cfg(target_os = "linux")]
fn publish_no_replace_linux(
    parent: &File,
    temporary_name: &OsStr,
    destination_name: &OsStr,
) -> Result<()> {
    use rustix::fs::{RenameFlags, renameat_with};

    renameat_with(
        parent,
        temporary_name,
        parent,
        destination_name,
        RenameFlags::NOREPLACE,
    )
    .map_err(|_| CaptureError::RecoveryPublicationFailed)
}

#[cfg(windows)]
fn publish_no_replace_windows(
    parent_path: &Path,
    temporary_name: &OsStr,
    destination_name: &OsStr,
) -> Result<()> {
    use std::os::windows::ffi::OsStrExt;
    use windows_sys::Win32::Storage::FileSystem::{MOVEFILE_WRITE_THROUGH, MoveFileExW};

    let temporary_path = parent_path.join(temporary_name);
    let destination_path = parent_path.join(destination_name);
    let temporary_wide: Vec<u16> = temporary_path
        .as_os_str()
        .encode_wide()
        .chain(std::iter::once(0))
        .collect();
    let destination_wide: Vec<u16> = destination_path
        .as_os_str()
        .encode_wide()
        .chain(std::iter::once(0))
        .collect();
    // Deliberately omit MOVEFILE_REPLACE_EXISTING. The no-replace behavior is
    // essential because the user may have selected an existing archive path.
    if unsafe {
        MoveFileExW(
            temporary_wide.as_ptr(),
            destination_wide.as_ptr(),
            MOVEFILE_WRITE_THROUGH,
        )
    } == 0
    {
        return Err(CaptureError::RecoveryPublicationFailed);
    }
    Ok(())
}

#[cfg(target_os = "linux")]
fn sync_parent_directory_linux(parent: &File) -> Result<()> {
    parent
        .sync_all()
        .map_err(|_| CaptureError::RecoveryPublicationFailed)
}

#[cfg(test)]
mod tests {
    #[cfg(unix)]
    use std::os::unix::fs::PermissionsExt;

    use super::*;
    use crate::capture::{
        AttachmentDescriptor, AttachmentRole, BrowserCaptureAction, BrowserCaptureMethod,
        BrowserProducer, BrowserSelectionCapture, CaptureEnvelopeKind, encode_attachment_capture,
        encode_browser_selection_capture,
    };

    fn capture(id: &str, created_at_ms: i64, text: &str) -> ArchivedCapture {
        ArchivedCapture {
            capture_id: id.to_owned(),
            created_at_ms,
            updated_at_ms: created_at_ms,
            idempotency_key: Zeroizing::new(legacy_archive_idempotency_key(id)),
            text: Zeroizing::new(text.to_owned()),
            payload: Zeroizing::new(encode_text_capture(text).expect("envelope")),
            payload_format: PayloadFormat::EnvelopeV1,
            append_intent: ArchivedAppendIntent::None,
            legacy_archive_v1: false,
            attachments: Vec::new(),
            annotation_intent: None,
        }
    }

    const ID_ONE: &str = "01993a2c-0d40-7000-9000-000000000001";
    const ID_TWO: &str = "01993a2c-0d41-7000-9000-000000000002";

    fn attachment_descriptor_for_test(attachment_id: &str, bytes: &[u8]) -> AttachmentDescriptor {
        use sha2::Digest as _;

        AttachmentDescriptor {
            attachment_id: attachment_id.to_owned(),
            role: AttachmentRole::Screenshot,
            media_type: "image/png".to_owned(),
            expected_size: u64::try_from(bytes.len()).expect("attachment size"),
            sha256: sha2::Sha256::digest(bytes)
                .iter()
                .map(|byte| format!("{byte:02x}"))
                .collect(),
            filename: Some("capture.png".to_owned()),
            dimensions: None,
            duration_ms: None,
        }
    }

    fn v4_payload_with_outer_attachment(
        outer_descriptor: &AttachmentDescriptor,
        bytes: &[u8],
    ) -> Vec<u8> {
        let inner_descriptor = attachment_descriptor_for_test(
            "01993a2c-0d40-7000-9000-000000000009",
            b"valid inner attachment",
        );
        let capture_payload = encode_attachment_capture(
            CaptureEnvelopeKind::Screenshot,
            Some("attachment recovery record"),
            vec![inner_descriptor],
        )
        .expect("valid inner attachment envelope");
        let idempotency_key = format!("compass:{ID_ONE}");
        let descriptor = serde_json::to_vec(outer_descriptor).expect("descriptor JSON");
        let mut record = Vec::new();
        record.push(PayloadFormat::EnvelopeV1.archive_tag());
        record.push(ArchivedAppendIntent::None.archive_tag());
        record.extend_from_slice(
            &u16::try_from(idempotency_key.len())
                .expect("idempotency key length")
                .to_be_bytes(),
        );
        record.extend_from_slice(idempotency_key.as_bytes());
        record.extend_from_slice(
            &u32::try_from(capture_payload.len())
                .expect("capture payload length")
                .to_be_bytes(),
        );
        record.extend_from_slice(&capture_payload);
        record.extend_from_slice(&1_u16.to_be_bytes());
        record.extend_from_slice(
            &u32::try_from(descriptor.len())
                .expect("descriptor length")
                .to_be_bytes(),
        );
        record.extend_from_slice(&descriptor);
        record.extend_from_slice(
            &u64::try_from(bytes.len())
                .expect("attachment byte length")
                .to_be_bytes(),
        );
        record.extend_from_slice(bytes);

        let mut payload = Vec::from(&PAYLOAD_MAGIC[..]);
        payload.push(PREVIOUS_ATTACHMENT_ARCHIVE_PAYLOAD_VERSION);
        payload.extend_from_slice(&1_u32.to_be_bytes());
        payload.extend_from_slice(Uuid::parse_str(ID_ONE).expect("capture UUID").as_bytes());
        payload.extend_from_slice(&1_i64.to_be_bytes());
        payload.extend_from_slice(&1_i64.to_be_bytes());
        payload.extend_from_slice(
            &u32::try_from(record.len())
                .expect("record length")
                .to_be_bytes(),
        );
        payload.extend_from_slice(&record);
        payload
    }

    #[test]
    fn deterministic_material_round_trips_without_plaintext() {
        let archive = create_archive_with_material(
            vec![capture(
                ID_ONE,
                1_723_421_800_000,
                "private recovery thought",
            )],
            "correct horse battery staple",
            [7_u8; ARCHIVE_SALT_LENGTH],
            [8_u8; ARCHIVE_NONCE_LENGTH],
        )
        .expect("archive");
        assert!(!String::from_utf8_lossy(&archive).contains("private recovery thought"));

        let directory = tempfile::tempdir().expect("directory");
        let path = directory.path().join("recovery.ccra");
        fs::write(&path, &*archive).expect("archive file");
        let recovered = read_recovery_archive(&path, "correct horse battery staple").expect("read");
        assert_eq!(recovered.len(), 1);
        assert_eq!(recovered[0].capture_id, ID_ONE);
        assert_eq!(recovered[0].created_at_ms, 1_723_421_800_000);
        assert_eq!(&*recovered[0].text, "private recovery thought");
    }

    #[test]
    fn legacy_v1_archives_remain_recoverable() {
        let mut payload = Vec::from(&PAYLOAD_MAGIC[..]);
        payload.push(LEGACY_ARCHIVE_PAYLOAD_VERSION);
        payload.extend_from_slice(&1_u32.to_be_bytes());
        payload.extend_from_slice(Uuid::parse_str(ID_ONE).expect("UUID").as_bytes());
        payload.extend_from_slice(&1_i64.to_be_bytes());
        payload.extend_from_slice(&1_i64.to_be_bytes());
        payload.extend_from_slice(&11_u32.to_be_bytes());
        payload.extend_from_slice(b"legacy text");
        let archive = archive_from_payload_for_test(payload, "password").expect("archive");
        let directory = tempfile::tempdir().expect("directory");
        let path = directory.path().join("legacy.ccra");
        fs::write(&path, archive).expect("archive file");

        let recovered = read_recovery_archive(&path, "password").expect("legacy archive");
        assert_eq!(&*recovered[0].text, "legacy text");
        assert_eq!(recovered[0].payload_format, PayloadFormat::LegacyBareText);
        assert!(recovered[0].legacy_archive_v1);
    }

    #[test]
    fn current_v2_archives_remain_recoverable_with_a_safe_legacy_key() {
        let envelope = encode_text_capture("v2 text").expect("envelope");
        let mut record = vec![
            PayloadFormat::EnvelopeV1.archive_tag(),
            ArchivedAppendIntent::None.archive_tag(),
        ];
        record.extend_from_slice(&envelope);
        let mut payload = Vec::from(&PAYLOAD_MAGIC[..]);
        payload.push(PREVIOUS_LEGACY_ARCHIVE_PAYLOAD_VERSION);
        payload.extend_from_slice(&1_u32.to_be_bytes());
        payload.extend_from_slice(Uuid::parse_str(ID_ONE).expect("UUID").as_bytes());
        payload.extend_from_slice(&1_i64.to_be_bytes());
        payload.extend_from_slice(&1_i64.to_be_bytes());
        payload.extend_from_slice(&u32::try_from(record.len()).expect("length").to_be_bytes());
        payload.extend_from_slice(&record);
        let archive = archive_from_payload_for_test(payload, "password").expect("archive");
        let directory = tempfile::tempdir().expect("directory");
        let path = directory.path().join("v2.ccra");
        fs::write(&path, archive).expect("archive file");

        let recovered = read_recovery_archive(&path, "password").expect("v2 archive");
        assert_eq!(&*recovered[0].text, "v2 text");
        assert_eq!(
            &*recovered[0].idempotency_key,
            &legacy_archive_idempotency_key(ID_ONE)
        );
    }

    #[test]
    fn v2_browser_archives_fail_closed_without_the_original_request_id() {
        let envelope = encode_browser_selection_capture(&BrowserSelectionCapture {
            action: BrowserCaptureAction::SaveSelection,
            selection_text: "browser selection".to_owned(),
            quote_prefix: None,
            quote_suffix: None,
            page_url: Some("https://example.test/".to_owned()),
            title: Some("Example".to_owned()),
            frame_url: None,
            producer: BrowserProducer::Chrome,
            extension_id: "aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa".to_owned(),
            method: BrowserCaptureMethod::WebextensionContextMenu,
        })
        .expect("browser envelope");
        let mut record = vec![
            PayloadFormat::EnvelopeV1.archive_tag(),
            ArchivedAppendIntent::None.archive_tag(),
        ];
        record.extend_from_slice(&envelope);
        let mut payload = Vec::from(&PAYLOAD_MAGIC[..]);
        payload.push(PREVIOUS_LEGACY_ARCHIVE_PAYLOAD_VERSION);
        payload.extend_from_slice(&1_u32.to_be_bytes());
        payload.extend_from_slice(Uuid::parse_str(ID_ONE).expect("UUID").as_bytes());
        payload.extend_from_slice(&1_i64.to_be_bytes());
        payload.extend_from_slice(&1_i64.to_be_bytes());
        payload.extend_from_slice(&u32::try_from(record.len()).expect("length").to_be_bytes());
        payload.extend_from_slice(&record);
        let archive = archive_from_payload_for_test(payload, "password").expect("archive");
        let directory = tempfile::tempdir().expect("directory");
        let path = directory.path().join("v2-browser.ccra");
        fs::write(&path, archive).expect("archive file");

        assert_eq!(
            read_recovery_archive(&path, "password")
                .err()
                .expect("missing browser identity must fail"),
            CaptureError::InvalidRecoveryArchive
        );
    }

    #[test]
    fn fresh_export_material_changes_the_archive_bytes() {
        let first = create_archive(vec![capture(ID_ONE, 1, "same")], "password").expect("first");
        let second = create_archive(vec![capture(ID_ONE, 1, "same")], "password").expect("second");
        assert_ne!(&*first, &*second);
    }

    #[test]
    fn v4_build_rejects_archive_wide_duplicate_idempotency_keys() {
        let first = capture(ID_ONE, 1, "first");
        let mut second = capture(ID_TWO, 2, "second");
        second.idempotency_key = Zeroizing::new(first.idempotency_key.to_string());

        assert_eq!(
            create_archive(vec![first, second], "password").expect_err("duplicate replay key"),
            CaptureError::InvalidRecoveryArchive
        );
    }

    #[test]
    fn wrong_password_and_corrupt_containers_share_a_redacted_error() {
        let archive = create_archive_with_material(
            vec![capture(ID_ONE, 1, "secret")],
            "password",
            [7_u8; ARCHIVE_SALT_LENGTH],
            [8_u8; ARCHIVE_NONCE_LENGTH],
        )
        .expect("archive");
        let directory = tempfile::tempdir().expect("directory");
        let path = directory.path().join("recovery.ccra");
        fs::write(&path, &*archive).expect("file");
        let wrong_password = read_recovery_archive(&path, "wrong")
            .err()
            .expect("wrong password");
        assert_eq!(wrong_password, CaptureError::InvalidRecoveryArchive);
        assert!(!wrong_password.to_string().contains("wrong"));
        assert!(!wrong_password.to_string().contains("recovery.ccra"));

        let mut corrupted = (*archive).clone();
        corrupted[ARCHIVE_HEADER_LENGTH] ^= 1;
        fs::write(&path, corrupted).expect("corrupted file");
        assert_eq!(
            read_recovery_archive(&path, "password")
                .err()
                .expect("corrupt"),
            CaptureError::InvalidRecoveryArchive
        );
    }

    #[test]
    fn v4_rejects_path_like_descriptors_and_mismatched_attachment_lengths() {
        let directory = tempfile::tempdir().expect("directory");
        let path = directory.path().join("malformed-v4.ccra");
        let bytes = b"v4 bounded attachment";
        let mut traversal =
            attachment_descriptor_for_test("01993a2c-0d40-7000-9000-000000000009", bytes);
        traversal.filename = Some("../outside.png".to_owned());
        let archive = archive_from_payload_for_test(
            v4_payload_with_outer_attachment(&traversal, bytes),
            "password",
        )
        .expect("authenticated malformed v4 archive");
        fs::write(&path, archive).expect("archive file");
        assert_eq!(
            read_recovery_archive(&path, "password")
                .err()
                .expect("path-like descriptor rejected"),
            CaptureError::InvalidRecoveryArchive
        );

        let mut oversized =
            attachment_descriptor_for_test("01993a2c-0d40-7000-9000-000000000009", bytes);
        oversized.expected_size = crate::capture::MAX_ATTACHMENT_BYTES;
        let archive = archive_from_payload_for_test(
            v4_payload_with_outer_attachment(&oversized, bytes),
            "password",
        )
        .expect("authenticated bounded-length v4 archive");
        fs::write(&path, archive).expect("archive file");
        assert_eq!(
            read_recovery_archive(&path, "password")
                .err()
                .expect("mismatched attachment length rejected"),
            CaptureError::InvalidRecoveryArchive
        );
    }

    #[test]
    fn header_changes_truncation_and_trailing_bytes_fail_before_import() {
        let archive = create_archive_with_material(
            vec![capture(ID_ONE, 1, "secret")],
            "password",
            [7_u8; ARCHIVE_SALT_LENGTH],
            [8_u8; ARCHIVE_NONCE_LENGTH],
        )
        .expect("archive");
        let directory = tempfile::tempdir().expect("directory");
        let path = directory.path().join("recovery.ccra");

        for mut malformed in [
            {
                let mut value = (*archive).clone();
                value[12] ^= 1;
                value
            },
            archive[..archive.len() - 1].to_vec(),
            {
                let mut value = (*archive).clone();
                value.push(0);
                value
            },
        ] {
            fs::write(&path, &malformed).expect("malformed file");
            assert_eq!(
                read_recovery_archive(&path, "password")
                    .err()
                    .expect("rejected"),
                CaptureError::InvalidRecoveryArchive
            );
            malformed.zeroize();
        }
    }

    #[test]
    fn nfc_passwords_match_without_trimming() {
        let archive = create_archive_with_material(
            vec![capture(ID_ONE, 1, "secret")],
            "cafe\u{301}",
            [7_u8; ARCHIVE_SALT_LENGTH],
            [8_u8; ARCHIVE_NONCE_LENGTH],
        )
        .expect("archive");
        let directory = tempfile::tempdir().expect("directory");
        let path = directory.path().join("recovery.ccra");
        fs::write(&path, &*archive).expect("file");
        assert!(read_recovery_archive(&path, "caf\u{e9}").is_ok());
        assert_eq!(
            read_recovery_archive(&path, " cafe\u{301}")
                .err()
                .expect("no trim"),
            CaptureError::InvalidRecoveryArchive
        );
    }

    #[test]
    fn payload_count_record_bounds_and_duplicate_ids_are_rejected() {
        let mut payload = Zeroizing::new(Vec::from(&PAYLOAD_MAGIC[..]));
        payload.push(ARCHIVE_PAYLOAD_VERSION);
        payload.extend_from_slice(
            &(u32::try_from(MAX_RECOVERY_CAPTURE_COUNT + 1).expect("count")).to_be_bytes(),
        );
        assert_eq!(
            parse_payload(&mut payload, ARCHIVE_PAYLOAD_VERSION)
                .err()
                .expect("count"),
            CaptureError::InvalidRecoveryArchive
        );

        let mut malformed = Zeroizing::new(Vec::from(&PAYLOAD_MAGIC[..]));
        malformed.push(ARCHIVE_PAYLOAD_VERSION);
        malformed.extend_from_slice(&1_u32.to_be_bytes());
        malformed.extend_from_slice(Uuid::parse_str(ID_ONE).expect("uuid").as_bytes());
        malformed.extend_from_slice(&1_i64.to_be_bytes());
        malformed.extend_from_slice(
            &(u32::try_from(MAX_CAPTURE_BYTES + 1).expect("length")).to_be_bytes(),
        );
        assert_eq!(
            parse_payload(&mut malformed, ARCHIVE_PAYLOAD_VERSION)
                .err()
                .expect("length"),
            CaptureError::InvalidRecoveryArchive
        );

        let duplicate = match build_payload(vec![capture(ID_ONE, 1, "a"), capture(ID_ONE, 2, "b")])
        {
            Err(error) => error,
            Ok(_) => panic!("export duplicate"),
        };
        assert_eq!(duplicate, CaptureError::InvalidRecoveryArchive);

        let invalid_timestamp = match build_payload(vec![ArchivedCapture {
            capture_id: ID_ONE.to_owned(),
            created_at_ms: -1,
            updated_at_ms: -1,
            idempotency_key: Zeroizing::new(legacy_archive_idempotency_key(ID_ONE)),
            text: Zeroizing::new("invalid timestamp".to_owned()),
            payload: Zeroizing::new(encode_text_capture("invalid timestamp").expect("envelope")),
            payload_format: PayloadFormat::EnvelopeV1,
            append_intent: ArchivedAppendIntent::None,
            legacy_archive_v1: false,
            attachments: Vec::new(),
            annotation_intent: None,
        }]) {
            Err(error) => error,
            Ok(_) => panic!("timestamp"),
        };
        assert_eq!(invalid_timestamp, CaptureError::InvalidRecoveryArchive);
    }

    #[test]
    fn v5_annotation_intent_rejects_mismatched_parent_and_unknown_mode_tag() {
        let mut mismatched_parent = capture(ID_ONE, 1, "screenshot intent");
        mismatched_parent.annotation_intent = Some(ArchivedAnnotationIntent {
            parent_capture_id: ID_TWO.to_owned(),
            intent_id: ID_TWO.to_owned(),
            mode: ArchivedAnnotationIntentMode::Write,
            created_at_ms: 1,
            updated_at_ms: 1,
            draft: Some(Zeroizing::new("private draft".to_owned())),
        });
        assert_eq!(
            build_payload(vec![mismatched_parent]).expect_err("parent must bind to record"),
            CaptureError::InvalidRecoveryArchive
        );

        let mut payload =
            build_payload(vec![capture(ID_ONE, 1, "ordinary capture")]).expect("valid v5 payload");
        let trailer = payload.last_mut().expect("v5 intent trailer");
        assert_eq!(*trailer, 0);
        *trailer = 3;
        let payload_version = payload[4];
        let error = match parse_payload(&mut payload, payload_version) {
            Err(error) => error,
            Ok(_) => panic!("unknown annotation mode"),
        };
        assert_eq!(error, CaptureError::InvalidRecoveryArchive);
    }

    #[test]
    fn oversized_declared_archive_is_rejected_before_kdf_or_payload_allocation() {
        let header = ArchiveHeader::new(
            [7_u8; ARCHIVE_SALT_LENGTH],
            [8_u8; ARCHIVE_NONCE_LENGTH],
            MAX_RECOVERY_ARCHIVE_BYTES + 1,
        )
        .expect("header");
        let directory = tempfile::tempdir().expect("directory");
        let path = directory.path().join("oversized.ccra");
        fs::write(path, header.serialize()).expect("header only file");
        assert_eq!(
            read_recovery_archive(&directory.path().join("oversized.ccra"), "password")
                .err()
                .expect("oversized"),
            CaptureError::InvalidRecoveryArchive
        );
    }

    #[test]
    fn publication_never_clobbers_and_writes_private_posix_files() {
        let directory = tempfile::tempdir().expect("directory");
        let path = directory.path().join("existing.ccra");
        fs::write(&path, b"do not replace").expect("existing destination");
        assert_eq!(
            write_recovery_archive(&path, vec![capture(ID_ONE, 1, "secret")], "password")
                .expect_err("no clobber"),
            CaptureError::RecoveryPublicationFailed
        );
        assert_eq!(fs::read(&path).expect("existing bytes"), b"do not replace");

        let fresh_path = directory.path().join("fresh.ccra");
        write_recovery_archive(&fresh_path, vec![capture(ID_TWO, 2, "secret")], "password")
            .expect("publish");
        #[cfg(unix)]
        assert_eq!(
            fs::metadata(&fresh_path)
                .expect("metadata")
                .permissions()
                .mode()
                & 0o777,
            0o600
        );
    }

    #[cfg(windows)]
    #[test]
    fn windows_publication_uses_a_parent_path_not_a_directory_file() {
        let directory = tempfile::tempdir().expect("directory");
        let destination = directory.path().join("windows.ccra");
        let destination_name = destination.file_name().expect("destination name");

        publish_archive_windows(b"archive", directory.path(), destination_name)
            .expect("Windows can publish from a parent path");
        assert_eq!(fs::read(&destination).expect("published bytes"), b"archive");
    }

    fn metadata_capture(
        id: &str,
        text: &str,
        title: Option<&str>,
        destination: Option<crate::capture::CaptureDestinationKind>,
        client_name: Option<&str>,
        content_format: Option<crate::capture::CaptureContentFormat>,
    ) -> ArchivedCapture {
        let base = encode_text_capture(text).expect("envelope");
        let payload = crate::capture::add_capture_metadata(
            &base,
            title,
            destination,
            client_name,
            content_format,
        )
        .expect("metadata envelope");
        ArchivedCapture {
            capture_id: id.to_owned(),
            created_at_ms: 1_792_000_000_000,
            updated_at_ms: 1_792_000_000_000,
            idempotency_key: Zeroizing::new(legacy_archive_idempotency_key(id)),
            text: Zeroizing::new(text.to_owned()),
            payload: Zeroizing::new(payload),
            payload_format: PayloadFormat::EnvelopeV1,
            append_intent: ArchivedAppendIntent::None,
            legacy_archive_v1: false,
            attachments: Vec::new(),
            annotation_intent: None,
        }
    }

    #[test]
    fn current_archives_choose_version_five_six_or_seven_and_round_trip_all_fields() {
        let old = capture(ID_ONE, 1, "Synthetic old archive");
        let old_archive = create_archive_with_material(
            vec![old],
            "password",
            [7_u8; ARCHIVE_SALT_LENGTH],
            [8_u8; ARCHIVE_NONCE_LENGTH],
        )
        .expect("old archive");
        assert_eq!(old_archive[5], ANNOTATION_ARCHIVE_PAYLOAD_VERSION);
        let recovered = read_recovery_archive_bytes(old_archive.clone(), "password").unwrap();
        let old_decoded =
            decode_capture_payload_details(recovered[0].payload_format, &recovered[0].payload)
                .unwrap();
        assert_eq!(old_decoded.title, None);
        assert_eq!(old_decoded.destination, None);
        assert_eq!(old_decoded.client_name, None);
        assert_eq!(old_decoded.content_format, None);

        let new = metadata_capture(
            ID_ONE,
            "Synthetic new archive",
            Some("Reading notes"),
            Some(crate::capture::CaptureDestinationKind::Task),
            Some("Synthetic laptop"),
            None,
        );
        let new_archive = create_archive_with_material(
            vec![new],
            "password",
            [7_u8; ARCHIVE_SALT_LENGTH],
            [8_u8; ARCHIVE_NONCE_LENGTH],
        )
        .expect("new archive");
        assert_eq!(new_archive[5], METADATA_ARCHIVE_PAYLOAD_VERSION);
        let recovered = read_recovery_archive_bytes(new_archive, "password").unwrap();
        assert_eq!(recovered[0].text.as_str(), "Synthetic new archive");
        let decoded = crate::capture::decode_capture_payload_details(
            recovered[0].payload_format,
            &recovered[0].payload,
        )
        .unwrap();
        assert_eq!(decoded.title.as_deref(), Some("Reading notes"));
        assert_eq!(
            decoded.destination,
            Some(crate::capture::CaptureDestinationKind::Task)
        );
        assert_eq!(decoded.client_name.as_deref(), Some("Synthetic laptop"));
        assert_eq!(decoded.content_format, None);

        let markdown = metadata_capture(
            ID_TWO,
            "**Synthetic** Markdown archive",
            None,
            None,
            None,
            Some(crate::capture::CaptureContentFormat::Markdown),
        );
        let markdown_archive = create_archive_with_material(
            vec![markdown],
            "password",
            [7_u8; ARCHIVE_SALT_LENGTH],
            [8_u8; ARCHIVE_NONCE_LENGTH],
        )
        .expect("markdown archive");
        assert_eq!(markdown_archive[5], ARCHIVE_PAYLOAD_VERSION);
        let recovered = read_recovery_archive_bytes(markdown_archive, "password").unwrap();
        let decoded = crate::capture::decode_capture_payload_details(
            recovered[0].payload_format,
            &recovered[0].payload,
        )
        .unwrap();
        assert_eq!(
            decoded.content_format,
            Some(crate::capture::CaptureContentFormat::Markdown)
        );

        let mut too_old = build_payload_with_version(
            vec![metadata_capture(
                ID_ONE,
                "Synthetic invalid",
                Some("Title"),
                None,
                None,
                None,
            )],
            ANNOTATION_ARCHIVE_PAYLOAD_VERSION,
        )
        .expect("builder produces bytes for the reader");
        // A version-five payload carrying a version-five envelope is refused.
        assert!(matches!(
            parse_payload(&mut too_old, ANNOTATION_ARCHIVE_PAYLOAD_VERSION),
            Err(CaptureError::InvalidRecoveryArchive)
        ));

        let mut version_six_markdown = build_payload_with_version(
            vec![metadata_capture(
                ID_ONE,
                "**Synthetic invalid** Markdown",
                None,
                None,
                None,
                Some(crate::capture::CaptureContentFormat::Markdown),
            )],
            METADATA_ARCHIVE_PAYLOAD_VERSION,
        )
        .expect("builder produces bytes for the reader");
        // Version six cannot carry a version-six envelope.
        assert!(matches!(
            parse_payload(&mut version_six_markdown, METADATA_ARCHIVE_PAYLOAD_VERSION),
            Err(CaptureError::InvalidRecoveryArchive)
        ));
    }

    #[test]
    fn payload_versions_one_to_seven_remain_readable() {
        let dir = tempfile::tempdir().unwrap();
        let write_and_read = |payload: Vec<u8>| {
            let archive = archive_from_payload_for_test(payload, "password").unwrap();
            let path = dir.path().join(format!("archive-{}.ccra", Uuid::now_v7()));
            fs::write(&path, archive).unwrap();
            read_recovery_archive(&path, "password").unwrap()
        };

        let mut v1 = Vec::from(&PAYLOAD_MAGIC[..]);
        v1.push(LEGACY_ARCHIVE_PAYLOAD_VERSION);
        v1.extend_from_slice(&1_u32.to_be_bytes());
        v1.extend_from_slice(Uuid::parse_str(ID_ONE).unwrap().as_bytes());
        v1.extend_from_slice(&1_i64.to_be_bytes());
        v1.extend_from_slice(&1_i64.to_be_bytes());
        v1.extend_from_slice(&10_u32.to_be_bytes());
        v1.extend_from_slice(b"v1 payload");
        let recovered_v1 = write_and_read(v1);
        assert_eq!(recovered_v1[0].text.as_str(), "v1 payload");

        let read_v2_capture = read_recovery_archive_bytes(
            Zeroizing::new(
                archive_from_payload_for_test(
                    {
                        let envelope = encode_text_capture("v2 payload").unwrap();
                        let mut record = vec![
                            PayloadFormat::EnvelopeV1.archive_tag(),
                            ArchivedAppendIntent::None.archive_tag(),
                        ];
                        record.extend_from_slice(&envelope);
                        let mut payload = Vec::from(&PAYLOAD_MAGIC[..]);
                        payload.push(PREVIOUS_LEGACY_ARCHIVE_PAYLOAD_VERSION);
                        payload.extend_from_slice(&1_u32.to_be_bytes());
                        payload.extend_from_slice(Uuid::parse_str(ID_ONE).unwrap().as_bytes());
                        payload.extend_from_slice(&1_i64.to_be_bytes());
                        payload.extend_from_slice(&1_i64.to_be_bytes());
                        payload.extend_from_slice(&(record.len() as u32).to_be_bytes());
                        payload.extend_from_slice(&record);
                        payload
                    },
                    "password",
                )
                .unwrap(),
            ),
            "password",
        )
        .unwrap();
        assert_eq!(read_v2_capture[0].text.as_str(), "v2 payload");

        let key = legacy_archive_idempotency_key(ID_ONE);
        let mut record = vec![
            PayloadFormat::EnvelopeV1.archive_tag(),
            ArchivedAppendIntent::None.archive_tag(),
        ];
        record.extend_from_slice(&(key.len() as u16).to_be_bytes());
        record.extend_from_slice(key.as_bytes());
        record.extend_from_slice(&encode_text_capture("v3 payload").unwrap());
        let mut v3 = Vec::from(&PAYLOAD_MAGIC[..]);
        v3.push(PREVIOUS_ARCHIVE_PAYLOAD_VERSION);
        v3.extend_from_slice(&1_u32.to_be_bytes());
        v3.extend_from_slice(Uuid::parse_str(ID_ONE).unwrap().as_bytes());
        v3.extend_from_slice(&1_i64.to_be_bytes());
        v3.extend_from_slice(&1_i64.to_be_bytes());
        v3.extend_from_slice(&(record.len() as u32).to_be_bytes());
        v3.extend_from_slice(&record);
        let recovered_v3 = write_and_read(v3);
        assert_eq!(recovered_v3[0].text.as_str(), "v3 payload");

        let inner_descriptor = attachment_descriptor_for_test(
            "01993a2c-0d40-7000-9000-000000000009",
            b"valid inner attachment",
        );
        let v4 = v4_payload_with_outer_attachment(&inner_descriptor, b"valid inner attachment");
        let recovered_v4 = write_and_read(v4);
        assert_eq!(recovered_v4[0].text.as_str(), "attachment recovery record");

        let old_capture = capture(ID_TWO, 2, "v5 payload");
        let mut v5 =
            build_payload_with_version(vec![old_capture], ANNOTATION_ARCHIVE_PAYLOAD_VERSION)
                .unwrap();
        assert_eq!(v5[4], ANNOTATION_ARCHIVE_PAYLOAD_VERSION);
        let parsed_v5 = parse_payload(&mut v5, ANNOTATION_ARCHIVE_PAYLOAD_VERSION).unwrap();
        assert_eq!(parsed_v5[0].text.as_str(), "v5 payload");

        let mut v6 = build_payload_with_version(
            vec![metadata_capture(
                ID_ONE,
                "v6 payload",
                Some("Synthetic v6 title"),
                None,
                Some("Synthetic v6 laptop"),
                None,
            )],
            METADATA_ARCHIVE_PAYLOAD_VERSION,
        )
        .unwrap();
        assert_eq!(v6[4], METADATA_ARCHIVE_PAYLOAD_VERSION);
        let parsed = parse_payload(&mut v6, METADATA_ARCHIVE_PAYLOAD_VERSION).unwrap();
        assert_eq!(parsed[0].text.as_str(), "v6 payload");
        let decoded =
            decode_capture_payload_details(parsed[0].payload_format, &parsed[0].payload).unwrap();
        assert_eq!(decoded.title.as_deref(), Some("Synthetic v6 title"));
        assert_eq!(decoded.client_name.as_deref(), Some("Synthetic v6 laptop"));
        assert_eq!(decoded.content_format, None);

        let mut v7 = build_payload_with_version(
            vec![metadata_capture(
                ID_ONE,
                "v7 payload",
                None,
                None,
                None,
                Some(crate::capture::CaptureContentFormat::Markdown),
            )],
            ARCHIVE_PAYLOAD_VERSION,
        )
        .unwrap();
        assert_eq!(v7[4], ARCHIVE_PAYLOAD_VERSION);
        let parsed = parse_payload(&mut v7, ARCHIVE_PAYLOAD_VERSION).unwrap();
        assert_eq!(parsed[0].text.as_str(), "v7 payload");
        let decoded =
            decode_capture_payload_details(parsed[0].payload_format, &parsed[0].payload).unwrap();
        assert_eq!(
            decoded.content_format,
            Some(crate::capture::CaptureContentFormat::Markdown)
        );
    }
}
