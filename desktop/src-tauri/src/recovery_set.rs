//! Authenticated collections of unchanged, bounded CCRA v5 archives.
use super::*;
use crate::recovery::{
    MAX_RECOVERY_ARCHIVE_BYTES, MAX_RECOVERY_CAPTURE_COUNT, derive_archive_key,
    read_recovery_archive_bytes,
};
use chacha20poly1305::{
    XChaCha20Poly1305, XNonce,
    aead::{Aead, KeyInit, Payload},
};
use serde::{Deserialize, Serialize};
use sha2::{Digest, Sha256};
use std::{
    collections::{BTreeMap, BTreeSet, HashSet},
    fs::File,
    io::Write,
};

const HEADER_BYTES: usize = 53;
const TAG_BYTES: usize = 16;
const MAX_MANIFEST_BYTES: usize = 16 * 1024 * 1024;
const PART_TARGET: usize = 64 * 1024 * 1024;
const PAYLOAD_HEADER: usize = 9;
const ARCHIVE_OVERHEAD: usize = crate::recovery::ARCHIVE_HEADER_LENGTH + TAG_BYTES;
const MANIFEST_AAD: &[u8] = b"pandatask-capture:recovery-set-manifest:v1\0";
const MANIFEST_NAME: &str = "manifest.pcrs";

#[derive(Debug, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct RecoverySetExportReceipt {
    pub capture_count: u32,
    pub part_count: u32,
}

#[derive(Debug, Serialize)]
#[serde(rename_all = "camelCase")]
pub struct RecoverySetImportReceipt {
    pub imported_count: u32,
    pub skipped_count: u32,
    pub completed_parts: u32,
    pub total_parts: u32,
    pub complete: bool,
    pub draft_restored: bool,
    pub draft_conflict: bool,
    pub error_code: Option<String>,
}

#[derive(Serialize, Deserialize)]
#[serde(deny_unknown_fields)]
struct SetManifest {
    version: u8,
    set_id: String,
    created_at_ms: i64,
    capture_count: u32,
    parts: Vec<Part>,
    ordinary_draft: Option<OrdinaryDraft>,
}

impl Drop for SetManifest {
    fn drop(&mut self) {
        if let Some(draft) = &mut self.ordinary_draft {
            draft.text.zeroize();
            if let Some(title) = draft.title.as_mut() {
                title.zeroize();
            }
            draft.paste_hint.zeroize();
        }
    }
}

#[derive(Serialize, Deserialize)]
#[serde(deny_unknown_fields)]
struct Part {
    index: u32,
    filename: String,
    bytes: u64,
    sha256: String,
    capture_ids: Vec<String>,
}

struct SnapshotKeyProvider;
impl KeyProvider for SnapshotKeyProvider {
    fn load_existing(&self) -> Result<Option<EncryptionKey>> {
        Err(CaptureError::KeyUnavailable)
    }
    fn store(&self, _key: &EncryptionKey) -> Result<()> {
        Err(CaptureError::KeyUnavailable)
    }
}

pub struct RecoverySetSnapshot {
    spool: Spool<SnapshotKeyProvider>,
}

pub struct RecoverySetImport {
    directory: File,
    manifest: SetManifest,
    passphrase: Zeroizing<String>,
}

struct Metadata {
    size: usize,
    parent: Option<String>,
    relation_id: Option<String>,
    intent_id: Option<String>,
    screenshot: bool,
}

impl<K: KeyProvider> Spool<K> {
    pub fn recovery_set_snapshot(&self) -> Result<RecoverySetSnapshot> {
        let connection = Connection::open_with_flags(&self.path, OpenFlags::SQLITE_OPEN_READ_ONLY)
            .map_err(unavailable)?;
        connection
            .execute_batch("PRAGMA query_only = ON; BEGIN DEFERRED;")
            .map_err(unavailable)?;
        // A constant-size read pins all tables before the caller releases its mutex.
        let _: String = connection
            .query_row(
                "SELECT value FROM spool_metadata WHERE key = 'schema_version'",
                [],
                |row| row.get(0),
            )
            .map_err(unavailable)?;
        let key = EncryptionKey::from_bytes(self.key.as_bytes())?;
        let canary = read_key_canary(&connection)?.ok_or(CaptureError::RecoveryUnavailable)?;
        verify_spool_key_canary(&key, canary.version, &canary.nonce, &canary.ciphertext)
            .map_err(|_| CaptureError::ExistingSpoolKeyMismatch)?;
        Ok(RecoverySetSnapshot {
            spool: Spool {
                connection,
                key,
                _key_provider: SnapshotKeyProvider,
                device_id: self.device_id.clone(),
                path: self.path.clone(),
                attachment_root: self.attachment_root.clone(),
                client_name: None,
                #[cfg(test)]
                test_fail_attachment_precommit_once: false,
                #[cfg(test)]
                test_fail_attachment_publication_once: false,
                #[cfg(test)]
                test_fail_attachment_repair: false,
                #[cfg(all(test, feature = "desktop-screenshot"))]
                test_fail_attachment_cleanup_remaining: 0,
            },
        })
    }
}

impl RecoverySetSnapshot {
    pub fn export(&self, destination: &Path, passphrase: &str) -> Result<RecoverySetExportReceipt> {
        self.export_with_target(destination, passphrase, PART_TARGET)
    }

    fn export_with_target(
        &self,
        destination: &Path,
        passphrase: &str,
        target: usize,
    ) -> Result<RecoverySetExportReceipt> {
        let mut metadata = BTreeMap::new();
        let mut identities = HashSet::new();
        self.spool
            .visit_recovery_export_captures(&self.spool.connection, |capture| {
                if metadata.len() >= MAX_RECOVERY_CAPTURE_COUNT
                    || !identities.insert(capture.idempotency_key.to_string())
                {
                    return Err(CaptureError::InvalidRecoveryArchive);
                }
                let info = capture_metadata(&capture)?;
                if metadata.insert(capture.capture_id.clone(), info).is_some() {
                    return Err(CaptureError::InvalidRecoveryArchive);
                }
                Ok(())
            })?;
        let order = topological_order(&metadata)?;
        let mut manifest = SetManifest {
            version: 1,
            set_id: Uuid::now_v7().to_string(),
            created_at_ms: now_ms()?,
            capture_count: u32::try_from(order.len()).map_err(unavailable)?,
            parts: Vec::new(),
            ordinary_draft: ordinary_draft::read_draft(&self.spool.connection, &self.spool.key)?,
        };
        for id in order {
            let size = metadata
                .get(&id)
                .ok_or(CaptureError::RecoveryUnavailable)?
                .size;
            let add_part = manifest.parts.last().is_none_or(|part| {
                !part.capture_ids.is_empty() && (part.bytes as usize).saturating_add(size) > target
            });
            if add_part {
                let index = u32::try_from(manifest.parts.len() + 1).map_err(unavailable)?;
                manifest.parts.push(Part {
                    index,
                    filename: part_filename(index),
                    bytes: (PAYLOAD_HEADER + ARCHIVE_OVERHEAD) as u64,
                    sha256: "0".repeat(64),
                    capture_ids: Vec::new(),
                });
            }
            let part = manifest
                .parts
                .last_mut()
                .ok_or(CaptureError::RecoveryUnavailable)?;
            part.bytes = part
                .bytes
                .checked_add(size as u64)
                .ok_or(CaptureError::RecoveryUnavailable)?;
            if part.bytes >= MAX_RECOVERY_ARCHIVE_BYTES as u64 {
                return Err(CaptureError::RecoveryUnavailable);
            }
            part.capture_ids.push(id);
        }
        validate_manifest_structure(&manifest)?;
        // Check the exact-sized manifest before opening any original attachment.
        let preview = Zeroizing::new(serde_json::to_vec(&manifest).map_err(unavailable)?);
        if preview.len() > MAX_MANIFEST_BYTES {
            return Err(CaptureError::RecoveryUnavailable);
        }
        drop(preview);
        drop(metadata);
        drop(identities);
        let draft_payload_version = manifest.ordinary_draft.as_ref().and_then(|draft| {
            if draft.content_format.is_some() {
                Some(crate::recovery::ARCHIVE_PAYLOAD_VERSION)
            } else if draft.title.is_some() || draft.destination.is_some() {
                Some(crate::recovery::METADATA_ARCHIVE_PAYLOAD_VERSION)
            } else {
                None
            }
        });
        let mut temporary = PrivateDirectory::create(destination)?;
        for part in &mut manifest.parts {
            let mut captures = Vec::new();
            for id in &part.capture_ids {
                let mut found = false;
                self.spool.visit_recovery_export_capture(
                    &self.spool.connection,
                    Some(id),
                    |mut capture| {
                        let descriptors = capture
                            .attachments
                            .iter()
                            .map(|attachment| attachment.descriptor.clone())
                            .collect::<Vec<_>>();
                        capture.attachments = self.spool.export_archived_attachments(
                            &self.spool.connection,
                            &capture.capture_id,
                            &descriptors,
                        )?;
                        captures.push(capture);
                        found = true;
                        Ok(())
                    },
                )?;
                if !found {
                    return Err(CaptureError::RecoveryUnavailable);
                }
            }
            crate::recovery::write_recovery_archive_for_set(
                &temporary.path.join(&part.filename),
                captures,
                passphrase,
                draft_payload_version,
            )?;
            let bytes = read_fixed_file(
                &temporary.directory,
                &part.filename,
                MAX_RECOVERY_ARCHIVE_BYTES,
            )?;
            if bytes.len() as u64 != part.bytes {
                return Err(CaptureError::RecoveryUnavailable);
            }
            part.sha256 = digest(&bytes);
        }
        let bytes = encrypt_manifest(&manifest, passphrase)?;
        write_private_file(&temporary.directory, MANIFEST_NAME, &bytes)?;
        temporary.directory.sync_all().map_err(unavailable)?;
        temporary.publish()?;
        Ok(RecoverySetExportReceipt {
            capture_count: manifest.capture_count,
            part_count: manifest.parts.len() as u32,
        })
    }
}

impl RecoverySetImport {
    pub fn open(manifest_path: &Path, passphrase: &str) -> Result<Self> {
        if manifest_path.file_name() != Some(std::ffi::OsStr::new(MANIFEST_NAME)) {
            return Err(CaptureError::InvalidRecoveryArchive);
        }
        let directory = open_directory(
            manifest_path
                .parent()
                .ok_or(CaptureError::InvalidRecoveryArchive)?,
        )?;
        let bytes = read_fixed_file(
            &directory,
            MANIFEST_NAME,
            MAX_MANIFEST_BYTES + HEADER_BYTES + TAG_BYTES,
        )?;
        let manifest = decrypt_manifest(&bytes, passphrase)?;
        validate_manifest_structure(&manifest)?;
        let import = Self {
            directory,
            manifest,
            passphrase: Zeroizing::new(passphrase.to_owned()),
        };
        import.validate_all_parts()?;
        Ok(import)
    }

    fn read_part(&self, part: &Part) -> Result<Vec<ArchivedCapture>> {
        let bytes = read_fixed_file(&self.directory, &part.filename, MAX_RECOVERY_ARCHIVE_BYTES)?;
        if bytes.len() as u64 != part.bytes
            || digest(&bytes) != part.sha256
            || !bytes
                .get(5)
                .is_some_and(|version| crate::recovery::supported_archive_payload_version(*version))
        {
            return Err(CaptureError::InvalidRecoveryArchive);
        }
        // The same no-follow file bytes are hashed and authenticated, without reopening a path.
        let captures = read_recovery_archive_bytes(bytes, &self.passphrase)?;
        if captures
            .iter()
            .map(|capture| &capture.capture_id)
            .ne(part.capture_ids.iter())
        {
            return Err(CaptureError::InvalidRecoveryArchive);
        }
        Ok(captures)
    }

    fn validate_all_parts(&self) -> Result<()> {
        self.validate_parts(|_| Ok(()))
    }

    fn validate_parts<F>(&self, mut check: F) -> Result<()>
    where
        F: FnMut(ArchivedCapture) -> Result<()>,
    {
        let mut seen = BTreeMap::new();
        let mut identities = HashSet::new();
        for part in &self.manifest.parts {
            let captures = self.read_part(part)?;
            for capture in captures {
                if !identities.insert(capture.idempotency_key.to_string()) {
                    return Err(CaptureError::InvalidRecoveryArchive);
                }
                let info = capture_metadata(&capture)?;
                if let Some(parent) = &info.parent
                    && !seen
                        .get(parent)
                        .is_some_and(|metadata: &Metadata| metadata.screenshot)
                {
                    return Err(CaptureError::InvalidRecoveryArchive);
                }
                if seen.insert(capture.capture_id.clone(), info).is_some() {
                    return Err(CaptureError::InvalidRecoveryArchive);
                }
                check(capture)?;
            }
        }
        let _ = topological_order(&seen)?;
        Ok(())
    }

    pub fn import_into<K: KeyProvider>(
        &mut self,
        spool: &mut Spool<K>,
    ) -> Result<RecoverySetImportReceipt> {
        self.import_with_publisher(spool, |root, staged, storage| {
            publish_staged(root, staged, storage)
        })
    }

    fn import_with_publisher<K: KeyProvider, F>(
        &mut self,
        spool: &mut Spool<K>,
        mut publish: F,
    ) -> Result<RecoverySetImportReceipt>
    where
        F: FnMut(&Path, &str, &str) -> Result<()>,
    {
        // Validate the entire immutable source again before any receiving writes.
        let staged: bool = spool
            .connection
            .query_row(
                "SELECT EXISTS(SELECT 1 FROM capture_attachments WHERE state = 'staged')",
                [],
                |row| row.get(0),
            )
            .map_err(unavailable)?;
        if staged {
            self.validate_all_parts()?;
            // Finish only an already-committed local staging journal before collision reads.
            spool.repair_attachment_publication()?;
        }
        self.validate_parts(|capture| {
                let prepared = prepare_recovery_capture(capture)?;
                preflight_recovery_collision(
                    &spool.connection,
                    &spool.key,
                    &spool.attachment_root,
                    &prepared,
                )?;
                preflight_recovery_annotation_intent(&spool.connection, &spool.key, &prepared)?;
                if let Some(intent) = &prepared.annotation_intent {
                    let owner: Option<String> = spool.connection.query_row(
                        "SELECT parent_capture_id FROM pending_annotation_intents WHERE intent_id = ?1",
                        [&intent.intent_id], |row| row.get(0),
                    ).optional().map_err(unavailable)?;
                    if owner
                        .as_deref()
                        .is_some_and(|owner| owner != intent.parent_capture_id)
                    {
                        return Err(CaptureError::InvalidRecoveryArchive);
                    }
                }
                Ok(())
        })?;
        let mut receipt = RecoverySetImportReceipt {
            imported_count: 0,
            skipped_count: 0,
            completed_parts: 0,
            total_parts: self.manifest.parts.len() as u32,
            complete: false,
            draft_restored: false,
            draft_conflict: false,
            error_code: None,
        };
        for part in &self.manifest.parts {
            let captures = match self.read_part(part) {
                Ok(captures) => captures,
                Err(error) => return interrupted(receipt, error),
            };
            let mut committed_counts = (0, 0);
            match spool.import_recovery_captures_with_publisher(
                captures,
                &mut publish,
                Some(&mut committed_counts),
            ) {
                Ok((imported, skipped)) => {
                    receipt.imported_count += imported;
                    receipt.skipped_count += skipped;
                    receipt.completed_parts += 1;
                }
                Err(error) => {
                    // Capture commit precedes publication. These counts come
                    // directly from that boundary, without depending on another
                    // successful DB read after a storage interruption.
                    receipt.imported_count += committed_counts.0;
                    receipt.skipped_count += committed_counts.1;
                    return interrupted(receipt, error);
                }
            }
        }
        if let Some(draft) = &self.manifest.ordinary_draft {
            match spool.restore_ordinary_draft_from_recovery(draft) {
                Ok(OrdinaryDraftRestoreOutcome::Restored) => receipt.draft_restored = true,
                Ok(OrdinaryDraftRestoreOutcome::Conflict) => receipt.draft_conflict = true,
                Ok(
                    OrdinaryDraftRestoreOutcome::Unchanged
                    | OrdinaryDraftRestoreOutcome::AlreadyCommitted,
                ) => {}
                Err(error) => return interrupted(receipt, error),
            }
        }
        receipt.complete = true;
        Ok(receipt)
    }
}

fn interrupted(
    mut receipt: RecoverySetImportReceipt,
    error: CaptureError,
) -> Result<RecoverySetImportReceipt> {
    if receipt.completed_parts == 0 && receipt.imported_count == 0 {
        return Err(error);
    }
    receipt.error_code = Some("recovery_unavailable".to_owned());
    Ok(receipt)
}

fn capture_metadata(capture: &ArchivedCapture) -> Result<Metadata> {
    let mut size = ArchiveV4LogicalSizeAccumulator::new();
    size.push(&ArchiveV4LogicalRecord {
        capture_id: &capture.capture_id,
        created_at_ms: capture.created_at_ms,
        updated_at_ms: capture.updated_at_ms,
        idempotency_key: &capture.idempotency_key,
        payload: &capture.payload,
        attachments: &capture.attachments,
        annotation_intent: capture.annotation_intent.as_ref(),
    })?;
    let size = size
        .finish()?
        .checked_sub(PAYLOAD_HEADER)
        .ok_or(CaptureError::InvalidRecoveryArchive)?;
    if size + PAYLOAD_HEADER + ARCHIVE_OVERHEAD >= MAX_RECOVERY_ARCHIVE_BYTES {
        return Err(CaptureError::RecoveryUnavailable);
    }
    let decoded =
        crate::capture::decode_capture_payload_details(capture.payload_format, &capture.payload)?;
    Ok(Metadata {
        size,
        parent: decoded
            .parent_relation
            .as_ref()
            .map(|relation| relation.parent_capture_id.clone()),
        relation_id: decoded.parent_relation.map(|relation| relation.relation_id),
        intent_id: capture
            .annotation_intent
            .as_ref()
            .map(|intent| intent.intent_id.clone()),
        screenshot: decoded
            .attachment_capture
            .is_some_and(|attachment| attachment.kind == CaptureEnvelopeKind::Screenshot),
    })
}

fn topological_order(records: &BTreeMap<String, Metadata>) -> Result<Vec<String>> {
    let mut ready = BTreeSet::new();
    let mut children: BTreeMap<&str, Vec<&str>> = BTreeMap::new();
    let mut workflow_ids = HashSet::new();
    for (id, record) in records {
        if let Some(intent) = &record.intent_id
            && (!record.screenshot || !workflow_ids.insert(intent))
        {
            return Err(CaptureError::InvalidRecoveryArchive);
        }
        if let Some(relation) = &record.relation_id
            && !workflow_ids.insert(relation)
        {
            return Err(CaptureError::InvalidRecoveryArchive);
        }
        if let Some(parent) = &record.parent {
            let parent_record = records
                .get(parent)
                .ok_or(CaptureError::InvalidRecoveryArchive)?;
            if !parent_record.screenshot || parent_record.intent_id.is_some() {
                return Err(CaptureError::InvalidRecoveryArchive);
            }
            children.entry(parent).or_default().push(id);
        } else {
            ready.insert(id.as_str());
        }
    }
    let mut order = Vec::with_capacity(records.len());
    while let Some(id) = ready.pop_first() {
        order.push(id.to_owned());
        if let Some(children) = children.get(id) {
            ready.extend(children.iter().copied());
        }
    }
    if order.len() != records.len() {
        return Err(CaptureError::InvalidRecoveryArchive);
    }
    Ok(order)
}

fn validate_manifest_structure(manifest: &SetManifest) -> Result<()> {
    let id = Uuid::parse_str(&manifest.set_id).map_err(invalid)?;
    if manifest.version != 1
        || id.to_string() != manifest.set_id
        || manifest.created_at_ms < 0
        || manifest.capture_count as usize > MAX_RECOVERY_CAPTURE_COUNT
        || manifest.parts.len() > MAX_RECOVERY_CAPTURE_COUNT
    {
        return Err(CaptureError::InvalidRecoveryArchive);
    }
    let mut count = 0_usize;
    let mut ids = HashSet::new();
    for (offset, part) in manifest.parts.iter().enumerate() {
        if part.index as usize != offset + 1
            || part.filename != part_filename(part.index)
            || part.capture_ids.is_empty()
            || part.bytes < (ARCHIVE_OVERHEAD + PAYLOAD_HEADER) as u64
            || part.bytes >= MAX_RECOVERY_ARCHIVE_BYTES as u64
            || !valid_digest(&part.sha256)
        {
            return Err(CaptureError::InvalidRecoveryArchive);
        }
        for id in &part.capture_ids {
            let uuid = Uuid::parse_str(id).map_err(invalid)?;
            if uuid.to_string() != *id || uuid.get_version_num() != 7 || !ids.insert(id) {
                return Err(CaptureError::InvalidRecoveryArchive);
            }
            count += 1;
            if count > MAX_RECOVERY_CAPTURE_COUNT {
                return Err(CaptureError::InvalidRecoveryArchive);
            }
        }
    }
    if count != manifest.capture_count as usize {
        return Err(CaptureError::InvalidRecoveryArchive);
    }
    if let Some(draft) = &manifest.ordinary_draft {
        ordinary_draft::validate_recovery_draft(draft)?;
    }
    Ok(())
}

fn encrypt_manifest(manifest: &SetManifest, passphrase: &str) -> Result<Zeroizing<Vec<u8>>> {
    let plaintext = Zeroizing::new(serde_json::to_vec(manifest).map_err(unavailable)?);
    if plaintext.len() > MAX_MANIFEST_BYTES {
        return Err(CaptureError::RecoveryUnavailable);
    }
    let mut header = [0_u8; HEADER_BYTES];
    header[..4].copy_from_slice(b"PCRS");
    header[4] = 1;
    getrandom::fill(&mut header[5..45]).map_err(unavailable)?;
    header[45..].copy_from_slice(&(plaintext.len() as u64).to_be_bytes());
    let salt: [u8; 16] = header[5..21].try_into().map_err(invalid)?;
    let key = derive_archive_key(passphrase, &salt)?;
    let cipher = XChaCha20Poly1305::new((&*key).into());
    let mut aad = MANIFEST_AAD.to_vec();
    aad.extend_from_slice(&header);
    let nonce = XNonce::try_from(&header[21..45]).map_err(unavailable)?;
    let encrypted = cipher
        .encrypt(
            &nonce,
            Payload {
                msg: &plaintext,
                aad: &aad,
            },
        )
        .map_err(unavailable)?;
    let mut bytes = Zeroizing::new(header.to_vec());
    bytes.extend_from_slice(&encrypted);
    Ok(bytes)
}

fn decrypt_manifest(bytes: &[u8], passphrase: &str) -> Result<SetManifest> {
    if bytes.len() < HEADER_BYTES + TAG_BYTES || &bytes[..4] != b"PCRS" || bytes[4] != 1 {
        return Err(CaptureError::InvalidRecoveryArchive);
    }
    let length = u64::from_be_bytes(bytes[45..53].try_into().map_err(invalid)?);
    if length > MAX_MANIFEST_BYTES as u64
        || bytes.len() as u64 != length + (HEADER_BYTES + TAG_BYTES) as u64
    {
        return Err(CaptureError::InvalidRecoveryArchive);
    }
    let salt: [u8; 16] = bytes[5..21].try_into().map_err(invalid)?;
    let key = derive_archive_key(passphrase, &salt)?;
    let cipher = XChaCha20Poly1305::new((&*key).into());
    let nonce = XNonce::try_from(&bytes[21..45]).map_err(invalid)?;
    let mut aad = MANIFEST_AAD.to_vec();
    aad.extend_from_slice(&bytes[..HEADER_BYTES]);
    let plaintext = Zeroizing::new(
        cipher
            .decrypt(
                &nonce,
                Payload {
                    msg: &bytes[HEADER_BYTES..],
                    aad: &aad,
                },
            )
            .map_err(invalid)?,
    );
    serde_json::from_slice(&plaintext).map_err(invalid)
}

fn part_filename(index: u32) -> String {
    format!("part-{index:06}.ccra")
}
fn digest(bytes: &[u8]) -> String {
    Sha256::digest(bytes)
        .iter()
        .map(|byte| format!("{byte:02x}"))
        .collect()
}
fn valid_digest(value: &str) -> bool {
    value.len() == 64
        && value
            .bytes()
            .all(|byte| byte.is_ascii_digit() || (b'a'..=b'f').contains(&byte))
}
fn invalid<T>(_: T) -> CaptureError {
    CaptureError::InvalidRecoveryArchive
}
fn unavailable<T>(_: T) -> CaptureError {
    CaptureError::RecoveryUnavailable
}

#[cfg(unix)]
fn open_directory(path: &Path) -> Result<File> {
    use rustix::fs::{Mode, OFlags, openat};
    let mut current = File::open(if path.is_absolute() { "/" } else { "." }).map_err(invalid)?;
    for component in path.components() {
        match component {
            std::path::Component::RootDir | std::path::Component::CurDir => {}
            std::path::Component::Normal(name) => {
                current = File::from(
                    openat(
                        &current,
                        name,
                        OFlags::RDONLY | OFlags::DIRECTORY | OFlags::NOFOLLOW | OFlags::CLOEXEC,
                        Mode::empty(),
                    )
                    .map_err(invalid)?,
                );
            }
            _ => return Err(CaptureError::InvalidRecoveryArchive),
        }
    }
    Ok(current)
}

#[cfg(unix)]
fn read_fixed_file(directory: &File, name: &str, maximum: usize) -> Result<Zeroizing<Vec<u8>>> {
    use rustix::fs::{Mode, OFlags, openat};
    let file = File::from(
        openat(
            directory,
            name,
            OFlags::RDONLY | OFlags::NOFOLLOW | OFlags::CLOEXEC | OFlags::NONBLOCK,
            Mode::empty(),
        )
        .map_err(invalid)?,
    );
    let metadata = file.metadata().map_err(invalid)?;
    if !metadata.is_file() || metadata.len() > maximum as u64 {
        return Err(CaptureError::InvalidRecoveryArchive);
    }
    let mut bytes = Zeroizing::new(Vec::new());
    bytes
        .try_reserve_exact(metadata.len() as usize)
        .map_err(invalid)?;
    file.take(maximum as u64 + 1)
        .read_to_end(&mut bytes)
        .map_err(invalid)?;
    if bytes.len() > maximum {
        return Err(CaptureError::InvalidRecoveryArchive);
    }
    Ok(bytes)
}

#[cfg(unix)]
fn write_private_file(directory: &File, name: &str, bytes: &[u8]) -> Result<()> {
    use rustix::fs::{Mode, OFlags, openat};
    let mut file = File::from(
        openat(
            directory,
            name,
            OFlags::CREATE | OFlags::EXCL | OFlags::WRONLY | OFlags::NOFOLLOW | OFlags::CLOEXEC,
            Mode::RUSR | Mode::WUSR,
        )
        .map_err(unavailable)?,
    );
    file.write_all(bytes).map_err(unavailable)?;
    file.sync_all().map_err(unavailable)
}

#[cfg(not(unix))]
fn open_directory(_path: &Path) -> Result<File> {
    Err(CaptureError::RecoveryUnavailable)
}
#[cfg(not(unix))]
fn read_fixed_file(_directory: &File, _name: &str, _maximum: usize) -> Result<Zeroizing<Vec<u8>>> {
    Err(CaptureError::RecoveryUnavailable)
}
#[cfg(not(unix))]
fn write_private_file(_directory: &File, _name: &str, _bytes: &[u8]) -> Result<()> {
    Err(CaptureError::RecoveryUnavailable)
}

struct PrivateDirectory {
    parent: File,
    directory: File,
    path: PathBuf,
    temporary_name: std::ffi::OsString,
    destination_name: std::ffi::OsString,
    published: bool,
}

impl PrivateDirectory {
    #[cfg(not(target_os = "linux"))]
    fn create(_destination: &Path) -> Result<Self> {
        Err(CaptureError::RecoveryPublicationFailed)
    }
    #[cfg(not(target_os = "linux"))]
    fn publish(&mut self) -> Result<()> {
        Err(CaptureError::RecoveryPublicationFailed)
    }
    #[cfg(target_os = "linux")]
    fn create(destination: &Path) -> Result<Self> {
        use rustix::fs::{Mode, mkdirat};
        let parent_path = destination
            .parent()
            .ok_or(CaptureError::RecoveryPublicationFailed)?;
        let destination_name = destination
            .file_name()
            .ok_or(CaptureError::RecoveryPublicationFailed)?
            .to_owned();
        let parent = open_directory(parent_path)?;
        let temporary_name =
            std::ffi::OsString::from(format!(".pandatask-recovery-{}.tmp", Uuid::now_v7()));
        mkdirat(
            &parent,
            &temporary_name,
            Mode::RUSR | Mode::WUSR | Mode::XUSR,
        )
        .map_err(unavailable)?;
        let path = parent_path.join(&temporary_name);
        let directory = match open_directory(&path) {
            Ok(directory) => directory,
            Err(error) => {
                let _ = fs::remove_dir(&path);
                return Err(error);
            }
        };
        Ok(Self {
            parent,
            directory,
            path,
            temporary_name,
            destination_name,
            published: false,
        })
    }

    #[cfg(target_os = "linux")]
    fn publish(&mut self) -> Result<()> {
        use rustix::fs::{RenameFlags, renameat_with};
        renameat_with(
            &self.parent,
            &self.temporary_name,
            &self.parent,
            &self.destination_name,
            RenameFlags::NOREPLACE,
        )
        .map_err(|_| CaptureError::RecoveryPublicationFailed)?;
        self.published = true;
        self.parent.sync_all().map_err(unavailable)
    }
}

impl Drop for PrivateDirectory {
    fn drop(&mut self) {
        if !self.published {
            let _ = fs::remove_dir_all(&self.path);
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::{
        capture::AttachmentRole, key_store::TestKeyProvider, recovery::ArchivedAppendIntent,
    };

    const PASSWORD: &str = "synthetic recovery password";

    fn fixture() -> (tempfile::TempDir, Spool<TestKeyProvider>) {
        let directory = tempfile::tempdir().expect("temporary directory");
        let spool = Spool::open(
            directory.path().join("state/spool.sqlite3"),
            TestKeyProvider::new([61; 32]),
        )
        .expect("isolated spool");
        (directory, spool)
    }

    fn descriptor(bytes: &[u8], role: AttachmentRole) -> AttachmentDescriptor {
        AttachmentDescriptor {
            attachment_id: Uuid::now_v7().to_string(),
            role,
            media_type: if role == AttachmentRole::Audio {
                "audio/wav"
            } else {
                "image/png"
            }
            .to_owned(),
            expected_size: bytes.len() as u64,
            sha256: digest(bytes),
            filename: None,
            dimensions: None,
            duration_ms: None,
        }
    }

    fn save_audio(
        spool: &mut Spool<TestKeyProvider>,
        bytes: Vec<u8>,
    ) -> (String, AttachmentDescriptor) {
        let descriptor = descriptor(&bytes, AttachmentRole::Audio);
        let receipt = spool
            .save_attachment_capture(
                CaptureEnvelopeKind::Voice,
                None,
                AttachmentInput {
                    descriptor: descriptor.clone(),
                    reader: Cursor::new(bytes),
                },
            )
            .expect("save encrypted audio");
        (receipt.capture_id, descriptor)
    }

    fn bytes_for(
        spool: &Spool<TestKeyProvider>,
        capture_id: &str,
        descriptor: &AttachmentDescriptor,
    ) -> Zeroizing<Vec<u8>> {
        spool
            .export_archived_attachments(
                &spool.connection,
                capture_id,
                std::slice::from_ref(descriptor),
            )
            .expect("read authenticated original")
            .pop()
            .expect("attachment")
            .bytes
    }

    fn manifest_at(destination: &Path) -> SetManifest {
        decrypt_manifest(
            &fs::read(destination.join(MANIFEST_NAME)).expect("manifest bytes"),
            PASSWORD,
        )
        .expect("authenticate manifest")
    }

    fn replace_manifest(destination: &Path, manifest: &SetManifest) {
        fs::write(
            destination.join(MANIFEST_NAME),
            encrypt_manifest(manifest, PASSWORD).expect("reseal test manifest"),
        )
        .expect("write fixture manifest");
    }

    #[test]
    fn pinned_snapshot_and_exact_reimport_survive_mutable_delivery_timestamp() {
        let (directory, mut source) = fixture();
        let capture = source
            .save_text_capture("pinned capture before snapshot")
            .expect("capture");
        let draft = source.load_ordinary_draft().expect("empty draft");
        let draft = source
            .update_ordinary_draft(
                &draft.draft_id,
                0,
                "pending protected composing text",
                None,
                None,
                None,
                None,
            )
            .expect("autosave");
        let snapshot = source.recovery_set_snapshot().expect("read-only snapshot");
        source
            .save_text_capture("capture after snapshot")
            .expect("later capture");
        let destination = directory.path().join("recovery-set");
        let exported = snapshot
            .export(&destination, PASSWORD)
            .expect("publish set");
        assert_eq!((exported.capture_count, exported.part_count), (1, 1));
        let manifest = manifest_at(&destination);
        assert_eq!(manifest.ordinary_draft.as_ref(), Some(&draft));
        assert_eq!(
            manifest.parts[0].capture_ids,
            vec![capture.capture_id.clone()]
        );
        let (_target_directory, mut target) = fixture();
        let mut imported = RecoverySetImport::open(&destination.join(MANIFEST_NAME), PASSWORD)
            .expect("preflight set");
        let receipt = imported.import_into(&mut target).expect("import set");
        assert!(receipt.complete && receipt.draft_restored && !receipt.draft_conflict);
        assert_eq!(receipt.imported_count, 1);
        assert_eq!(target.load_ordinary_draft().expect("restored draft"), draft);
        target
            .mark_delivery_committed(&capture.capture_id, &capture.capture_id, "committed", false)
            .expect("mutable delivery timestamp");
        target
            .connection
            .execute(
                "UPDATE captures SET updated_at_ms = updated_at_ms + 1000 WHERE capture_id=?1",
                [&capture.capture_id],
            )
            .expect("deterministic timestamp difference");
        let retry = imported
            .import_into(&mut target)
            .expect("exact reimport after delivery");
        assert!(retry.complete);
        assert_eq!((retry.imported_count, retry.skipped_count), (0, 1));
        // The same relaxation applies to legacy single-file imports.
        let legacy = directory.path().join("legacy.ccra");
        source
            .export_recovery_archive(&legacy, PASSWORD)
            .expect("legacy export");
        let (count, skipped) = target
            .import_recovery_archive(&legacy, PASSWORD)
            .expect("legacy reimport after mutable timestamp");
        assert_eq!((count, skipped), (1, 1));
        let binding: Option<String> = target
            .connection
            .query_row(
                "SELECT profile_id FROM capture_destinations WHERE capture_id=?1",
                [&capture.capture_id],
                |row| row.get(0),
            )
            .expect("unassigned import");
        assert!(binding.is_none());
        #[cfg(unix)]
        {
            assert_eq!(
                fs::metadata(&destination)
                    .expect("directory mode")
                    .permissions()
                    .mode()
                    & 0o777,
                0o700
            );
            for entry in fs::read_dir(&destination).expect("set entries") {
                assert_eq!(
                    entry
                        .expect("entry")
                        .metadata()
                        .expect("file mode")
                        .permissions()
                        .mode()
                        & 0o777,
                    0o600
                );
            }
        }
    }

    #[test]
    fn invalid_parts_password_paths_and_identities_fail_before_receiving_writes() {
        let (directory, mut source) = fixture();
        source
            .save_text_capture("first synthetic record")
            .expect("capture");
        source
            .save_text_capture("second synthetic record")
            .expect("capture");
        let destination = directory.path().join("set");
        source
            .recovery_set_snapshot()
            .expect("snapshot")
            .export_with_target(&destination, PASSWORD, 1)
            .expect("two part fixture");
        assert!(
            RecoverySetImport::open(&destination.join(MANIFEST_NAME), "wrong password").is_err()
        );
        let first = destination.join(part_filename(1));
        let second = destination.join(part_filename(2));
        let original_first = fs::read(&first).expect("first bytes");
        let original_second = fs::read(&second).expect("second bytes");
        fs::remove_file(&second).expect("missing part fixture");
        assert!(RecoverySetImport::open(&destination.join(MANIFEST_NAME), PASSWORD).is_err());
        fs::write(&second, &original_second).expect("restore second part");
        fs::write(&first, &original_second).expect("reordered part fixture");
        fs::write(&second, &original_first).expect("reordered second fixture");
        assert!(RecoverySetImport::open(&destination.join(MANIFEST_NAME), PASSWORD).is_err());
        fs::write(&first, &original_first).expect("restore first");
        fs::write(&second, &original_second).expect("restore second");
        let mut manifest = manifest_at(&destination);
        let filename = manifest.parts[0].filename.clone();
        manifest.parts[0].filename = "../outside.ccra".to_owned();
        replace_manifest(&destination, &manifest);
        assert!(RecoverySetImport::open(&destination.join(MANIFEST_NAME), PASSWORD).is_err());
        manifest.parts[0].filename = filename;
        let second_ids = manifest.parts[1].capture_ids.clone();
        manifest.parts[1].capture_ids = manifest.parts[0].capture_ids.clone();
        replace_manifest(&destination, &manifest);
        assert!(RecoverySetImport::open(&destination.join(MANIFEST_NAME), PASSWORD).is_err());
        manifest.parts[1].capture_ids = second_ids;
        replace_manifest(&destination, &manifest);
        #[cfg(unix)]
        {
            fs::remove_file(&first).expect("replace with symlink");
            std::os::unix::fs::symlink(&second, &first).expect("part symlink");
            assert!(RecoverySetImport::open(&destination.join(MANIFEST_NAME), PASSWORD).is_err());
            fs::remove_file(&first).expect("remove symlink");
            fs::write(&first, &original_first).expect("restore original");
            let link = directory.path().join("symlinked-set");
            std::os::unix::fs::symlink(&destination, &link).expect("directory symlink");
            assert!(RecoverySetImport::open(&link.join(MANIFEST_NAME), PASSWORD).is_err());
        }
        let mut valid = RecoverySetImport::open(&destination.join(MANIFEST_NAME), PASSWORD)
            .expect("valid preflight");
        let mut changed = original_second.clone();
        changed[100] ^= 1;
        fs::write(&second, changed).expect("post-open mutation");
        let (_target_directory, mut target) = fixture();
        assert!(valid.import_into(&mut target).is_err());
        let count: i64 = target
            .connection
            .query_row("SELECT COUNT(*) FROM captures", [], |row| row.get(0))
            .expect("no receiving writes");
        assert_eq!(count, 0);
        assert_eq!(
            fs::read(&first).expect("source original unchanged"),
            original_first
        );
    }

    #[test]
    fn partial_publication_reports_durable_imports_and_exact_retry_repairs_journal() {
        let (directory, mut source) = fixture();
        let a = save_audio(&mut source, vec![11; 4096]);
        let b = save_audio(&mut source, vec![22; 4096]);
        let destination = directory.path().join("set");
        source
            .recovery_set_snapshot()
            .expect("snapshot")
            .export_with_target(&destination, PASSWORD, 1)
            .expect("multipart fixture");
        let (_target_directory, mut target) = fixture();
        let mut imported = RecoverySetImport::open(&destination.join(MANIFEST_NAME), PASSWORD)
            .expect("authenticate entire set");
        let mut calls = 0;
        let partial = imported
            .import_with_publisher(&mut target, |root, staged, storage| {
                calls += 1;
                if calls == 2 {
                    Err(CaptureError::StorageUnavailable)
                } else {
                    publish_staged(root, staged, storage)
                }
            })
            .expect("partial receipt after durable mutation");
        assert!(!partial.complete);
        assert_eq!(
            (
                partial.imported_count,
                partial.completed_parts,
                partial.total_parts
            ),
            (2, 1, 2)
        );
        assert_eq!(partial.error_code.as_deref(), Some("recovery_unavailable"));
        let resumed = imported
            .import_into(&mut target)
            .expect("repair and retry same object");
        assert!(resumed.complete);
        assert_eq!(
            (
                resumed.imported_count,
                resumed.skipped_count,
                resumed.completed_parts
            ),
            (0, 2, 2)
        );
        assert_eq!(bytes_for(&target, &a.0, &a.1).as_slice(), vec![11; 4096]);
        assert_eq!(bytes_for(&target, &b.0, &b.1).as_slice(), vec![22; 4096]);
    }

    fn archived(
        id: &str,
        payload: Vec<u8>,
        attachments: Vec<ArchivedAttachment>,
    ) -> ArchivedCapture {
        ArchivedCapture {
            capture_id: id.to_owned(),
            created_at_ms: 1,
            updated_at_ms: 1,
            idempotency_key: Zeroizing::new(format!("compass:{id}")),
            text: Zeroizing::new(String::new()),
            payload: Zeroizing::new(payload),
            payload_format: PayloadFormat::EnvelopeV1,
            append_intent: ArchivedAppendIntent::None,
            legacy_archive_v1: false,
            attachments,
            annotation_intent: None,
        }
    }

    #[test]
    fn reversed_uuid_annotation_is_topologically_packed_across_parts() {
        let (directory, mut source) = fixture();
        let parent = "01993a2c-0d40-7000-9000-000000000999";
        let child = "01993a2c-0d40-7000-9000-000000000001";
        let relation = CaptureRelationReference {
            relation_id: Uuid::now_v7().to_string(),
            parent_capture_id: parent.to_owned(),
            kind: CaptureRelationKind::Annotation,
        };
        let bytes = vec![3; 1024];
        let descriptor = descriptor(&bytes, AttachmentRole::Screenshot);
        let parent_record = archived(
            parent,
            encode_attachment_capture(
                CaptureEnvelopeKind::Screenshot,
                None,
                vec![descriptor.clone()],
            )
            .expect("parent envelope"),
            vec![ArchivedAttachment {
                descriptor,
                bytes: Zeroizing::new(bytes),
            }],
        );
        let child_record = archived(
            child,
            encode_text_annotation_capture("cross-part annotation", relation)
                .expect("child envelope"),
            Vec::new(),
        );
        source
            .import_recovery_captures_with_publisher(
                vec![child_record, parent_record],
                publish_staged,
                None,
            )
            .expect("seed reverse UUID source");
        let destination = directory.path().join("set");
        source
            .recovery_set_snapshot()
            .expect("snapshot")
            .export_with_target(&destination, PASSWORD, 1)
            .expect("topological export");
        let manifest = manifest_at(&destination);
        assert_eq!(manifest.parts[0].capture_ids, vec![parent]);
        assert_eq!(manifest.parts[1].capture_ids, vec![child]);
        let (_target_directory, mut target) = fixture();
        let receipt = RecoverySetImport::open(&destination.join(MANIFEST_NAME), PASSWORD)
            .expect("validate parent before child")
            .import_into(&mut target)
            .expect("import annotation across parts");
        assert!(receipt.complete);
        assert_eq!(receipt.imported_count, 2);
        assert_eq!(
            target.get_capture(child).expect("restored child").text,
            "cross-part annotation"
        );
    }

    #[test]
    fn failed_export_preserves_destination_and_deleted_original_cannot_publish_success() {
        let (directory, mut source) = fixture();
        let original = save_audio(&mut source, vec![7; 4096]);
        let destination = directory.path().join("existing");
        fs::create_dir(&destination).expect("existing destination");
        fs::write(destination.join("sentinel"), b"preserve me").expect("existing sentinel");
        assert!(
            source
                .recovery_set_snapshot()
                .expect("snapshot")
                .export(&destination, PASSWORD)
                .is_err()
        );
        assert_eq!(
            fs::read(destination.join("sentinel")).expect("sentinel retained"),
            b"preserve me"
        );
        let snapshot = source.recovery_set_snapshot().expect("pinned original");
        source
            .delete_capture(&original.0)
            .expect("delete original after snapshot");
        let incomplete = directory.path().join("incomplete");
        assert!(snapshot.export(&incomplete, PASSWORD).is_err());
        assert!(!incomplete.exists());
        assert!(
            fs::read_dir(directory.path())
                .expect("temporary entries")
                .all(|entry| !entry
                    .expect("entry")
                    .file_name()
                    .to_string_lossy()
                    .starts_with(".pandatask-recovery-"))
        );
    }

    fn wave(size: usize, sample: u8) -> Vec<u8> {
        let data_len = size - 44;
        let mut bytes = Vec::with_capacity(size);
        bytes.extend_from_slice(b"RIFF");
        bytes.extend_from_slice(&((size - 8) as u32).to_le_bytes());
        bytes.extend_from_slice(b"WAVEfmt ");
        bytes.extend_from_slice(&16_u32.to_le_bytes());
        bytes.extend_from_slice(&1_u16.to_le_bytes());
        bytes.extend_from_slice(&1_u16.to_le_bytes());
        bytes.extend_from_slice(&192000_u32.to_le_bytes());
        bytes.extend_from_slice(&384000_u32.to_le_bytes());
        bytes.extend_from_slice(&2_u16.to_le_bytes());
        bytes.extend_from_slice(&16_u16.to_le_bytes());
        bytes.extend_from_slice(b"data");
        bytes.extend_from_slice(&(data_len as u32).to_le_bytes());
        bytes.resize(size, sample);
        bytes
    }

    #[test]
    fn metadata_preflight_rejects_missing_parents_cycles_and_annotation_intent_conflicts() {
        let info = |parent: Option<&str>, intent: Option<&str>, relation: Option<&str>| Metadata {
            size: 1,
            parent: parent.map(str::to_owned),
            intent_id: intent.map(str::to_owned),
            relation_id: relation.map(str::to_owned),
            screenshot: true,
        };
        let missing = BTreeMap::from([(
            "child".to_owned(),
            info(Some("missing"), None, Some("relation")),
        )]);
        assert!(topological_order(&missing).is_err());
        let cycle = BTreeMap::from([
            ("a".to_owned(), info(Some("b"), None, Some("relation-a"))),
            ("b".to_owned(), info(Some("a"), None, Some("relation-b"))),
        ]);
        assert!(topological_order(&cycle).is_err());
        let conflict = BTreeMap::from([
            (
                "parent".to_owned(),
                info(None, Some("unfinished-intent"), None),
            ),
            (
                "child".to_owned(),
                info(Some("parent"), None, Some("completed-relation")),
            ),
        ]);
        assert!(topological_order(&conflict).is_err());
    }

    #[test]
    #[ignore = "large bounded media fixture; run separately with one test thread"]
    fn collection_larger_than_legacy_ceiling_round_trips_original_audio_bytes() {
        let (directory, mut source) = fixture();
        let size = 70 * 1024 * 1024;
        let a = save_audio(&mut source, wave(size, 17));
        let b = save_audio(&mut source, wave(size, 29));
        let destination = directory.path().join("large-set");
        let exported = source
            .recovery_set_snapshot()
            .expect("snapshot")
            .export(&destination, PASSWORD)
            .expect("export beyond one archive ceiling");
        assert_eq!((exported.capture_count, exported.part_count), (2, 2));
        let manifest = manifest_at(&destination);
        assert!(
            manifest.parts.iter().map(|part| part.bytes).sum::<u64>()
                > MAX_RECOVERY_ARCHIVE_BYTES as u64
        );
        assert!(
            manifest
                .parts
                .iter()
                .all(|part| part.bytes < MAX_RECOVERY_ARCHIVE_BYTES as u64)
        );
        let (_target_directory, mut target) = fixture();
        let mut imported = RecoverySetImport::open(&destination.join(MANIFEST_NAME), PASSWORD)
            .expect("verify full large set");
        let receipt = imported
            .import_into(&mut target)
            .expect("import full large set");
        assert!(receipt.complete);
        assert_eq!(receipt.imported_count, 2);
        for (id, descriptor, sample) in [(&a.0, &a.1, 17), (&b.0, &b.1, 29)] {
            let original = bytes_for(&target, id, descriptor);
            assert_eq!(original.len(), size);
            assert_eq!(digest(&original), descriptor.sha256);
            assert_eq!(&original[..4], b"RIFF");
            assert!(original[44..].iter().all(|byte| *byte == sample));
        }
        let retry = imported
            .import_into(&mut target)
            .expect("large set exact retry");
        assert_eq!((retry.imported_count, retry.skipped_count), (0, 2));
    }

    #[test]
    fn recovery_set_round_trips_metadata_and_marks_new_drafts_with_payload_six() {
        let (directory, mut source) = fixture();
        source
            .set_client_name(Some("Synthetic laptop".into()))
            .unwrap();
        let draft = source.load_ordinary_draft().unwrap();
        let draft = source
            .update_ordinary_draft(
                &draft.draft_id,
                0,
                "Synthetic task body",
                None,
                Some("Synthetic task title".into()),
                Some(crate::capture::CaptureDestinationKind::Task),
                None,
            )
            .unwrap();
        let committed = source
            .commit_ordinary_draft(&draft.draft_id, draft.revision)
            .unwrap();
        let draft = source.load_ordinary_draft().unwrap();
        source
            .update_ordinary_draft(
                &draft.draft_id,
                0,
                "Synthetic pending draft",
                None,
                Some("Synthetic draft title".into()),
                Some(crate::capture::CaptureDestinationKind::Task),
                None,
            )
            .expect("pending titled draft");
        let destination = directory.path().join("titled-set");
        let exported = source
            .recovery_set_snapshot()
            .unwrap()
            .export(&destination, PASSWORD)
            .unwrap();
        assert_eq!(exported.capture_count, 1);
        let part = fs::read(destination.join("part-000001.ccra")).unwrap();
        assert_eq!(part[5], crate::recovery::METADATA_ARCHIVE_PAYLOAD_VERSION);

        let (_target_dir, mut target) = fixture();
        let mut imported =
            RecoverySetImport::open(&destination.join(MANIFEST_NAME), PASSWORD).unwrap();
        let receipt = imported.import_into(&mut target).unwrap();
        assert!(receipt.complete);
        assert!(receipt.draft_restored);
        assert_eq!(receipt.imported_count, 1);
        let capture = target
            .get_capture(&committed.receipt.capture_id)
            .expect("imported capture");
        assert_eq!(capture.title.as_deref(), Some("Synthetic task title"));
        assert_eq!(
            capture.destination,
            Some(crate::capture::CaptureDestinationKind::Task)
        );
        assert_eq!(capture.client_name.as_deref(), Some("Synthetic laptop"));
        let draft = target.load_ordinary_draft().unwrap();
        assert_eq!(draft.title.as_deref(), Some("Synthetic draft title"));
        assert_eq!(
            draft.destination,
            Some(crate::capture::CaptureDestinationKind::Task)
        );
        let destination = target
            .destination_for_capture(&committed.receipt.capture_id)
            .unwrap();
        assert_eq!(destination.state, "protected_local");
        assert!(destination.profile_id.is_none());
    }

    #[test]
    fn a_draft_with_new_fields_forces_payload_six_for_an_otherwise_legacy_set() {
        let (directory, mut source) = fixture();
        source
            .save_text_capture("Synthetic legacy capture")
            .unwrap();
        let draft = source.load_ordinary_draft().unwrap();
        source
            .update_ordinary_draft(
                &draft.draft_id,
                0,
                "Synthetic draft",
                None,
                Some("Synthetic draft title".into()),
                None,
                None,
            )
            .unwrap();
        let destination = directory.path().join("draft-title-set");
        source
            .recovery_set_snapshot()
            .unwrap()
            .export(&destination, PASSWORD)
            .unwrap();
        let part = fs::read(destination.join("part-000001.ccra")).unwrap();
        assert_eq!(part[5], crate::recovery::METADATA_ARCHIVE_PAYLOAD_VERSION);

        let (_old_dir, mut old_source) = fixture();
        old_source
            .save_text_capture("Synthetic legacy capture")
            .unwrap();
        let legacy_destination = directory.path().join("legacy-set");
        old_source
            .recovery_set_snapshot()
            .unwrap()
            .export(&legacy_destination, PASSWORD)
            .unwrap();
        let part = fs::read(legacy_destination.join("part-000001.ccra")).unwrap();
        assert_eq!(part[5], 5);
        let mut imported =
            RecoverySetImport::open(&legacy_destination.join(MANIFEST_NAME), PASSWORD).unwrap();
        let (_target_dir, mut target) = fixture();
        assert!(imported.import_into(&mut target).unwrap().complete);
    }

    #[test]
    fn markdown_draft_and_capture_force_payload_seven_and_round_trip() {
        let (directory, mut source) = fixture();
        source
            .save_text_capture("Synthetic legacy capture")
            .unwrap();
        let draft = source.load_ordinary_draft().unwrap();
        let draft = source
            .update_ordinary_draft(
                &draft.draft_id,
                0,
                "**Pending** Markdown draft",
                None,
                None,
                None,
                Some(crate::capture::CaptureContentFormat::Markdown),
            )
            .unwrap();
        let draft_destination = directory.path().join("markdown-draft-set");
        source
            .recovery_set_snapshot()
            .unwrap()
            .export(&draft_destination, PASSWORD)
            .unwrap();
        let part = fs::read(draft_destination.join("part-000001.ccra")).unwrap();
        assert_eq!(part[5], crate::recovery::ARCHIVE_PAYLOAD_VERSION);
        let (_target_dir, mut target) = fixture();
        RecoverySetImport::open(&draft_destination.join(MANIFEST_NAME), PASSWORD)
            .unwrap()
            .import_into(&mut target)
            .unwrap();
        assert_eq!(
            target.load_ordinary_draft().unwrap().content_format,
            Some(crate::capture::CaptureContentFormat::Markdown)
        );

        let committed = source
            .commit_ordinary_draft(&draft.draft_id, draft.revision)
            .unwrap();
        let capture_destination = directory.path().join("markdown-capture-set");
        source
            .recovery_set_snapshot()
            .unwrap()
            .export(&capture_destination, PASSWORD)
            .unwrap();
        let part = fs::read(capture_destination.join("part-000001.ccra")).unwrap();
        assert_eq!(part[5], crate::recovery::ARCHIVE_PAYLOAD_VERSION);
        let (_capture_target_dir, mut capture_target) = fixture();
        let mut imported =
            RecoverySetImport::open(&capture_destination.join(MANIFEST_NAME), PASSWORD).unwrap();
        assert!(imported.import_into(&mut capture_target).unwrap().complete);
        let capture = capture_target
            .get_capture(&committed.receipt.capture_id)
            .expect("imported Markdown capture");
        assert_eq!(capture.text, "**Pending** Markdown draft");
        assert_eq!(
            capture.content_format,
            Some(crate::capture::CaptureContentFormat::Markdown)
        );
    }
}
