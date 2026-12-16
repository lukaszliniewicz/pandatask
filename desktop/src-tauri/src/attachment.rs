//! Encrypted, streamable local attachment files.
//!
//! Attachment bytes never enter SQLite: the database has only resume-safe
//! opaque identifiers, size, digest, and state.  Each file is a sequence of
//! independently authenticated chunks so an upload can stream raw decrypted
//! bytes without buffering the v1 256 MiB limit in memory.

use std::{
    fs::{self, File, OpenOptions},
    io::{Read, Write},
    path::{Path, PathBuf},
};

use chacha20poly1305::{
    XChaCha20Poly1305, XNonce,
    aead::{Aead, KeyInit, Payload},
};
use sha2::Digest;
#[cfg(unix)]
use std::os::unix::fs::{OpenOptionsExt, PermissionsExt};
use zeroize::{Zeroize, Zeroizing};

use crate::{
    capture::{
        AttachmentDescriptor, MAX_ATTACHMENT_BYTES, attachment_descriptor_digest,
        validate_attachment_descriptor,
    },
    error::{CaptureError, Result},
    key_store::EncryptionKey,
};

const MAGIC: &[u8; 4] = b"CCAT";
const VERSION: u8 = 1;
const HEADER_LEN: usize = 4 + 1 + 4 + 8 + 24 + 32;
const TAG_LEN: usize = 16;
const CHUNK_BYTES: usize = 64 * 1024;
// Legacy domain kept verbatim: existing encrypted attachment chunks were
// sealed with it, so renaming it would make them unreadable.
const AAD_DOMAIN: &[u8] = b"carlina-compass:attachment-chunk:v1\0";

#[derive(Clone, Debug)]
pub(crate) struct StagedAttachment {
    pub(crate) storage_name: String,
    pub(crate) staged_name: String,
    pub(crate) expected_size: u64,
    pub(crate) sha256: String,
}

/// A raw, decrypting reader with a known exact output length.  It is safe to
/// hand directly to `reqwest::blocking::Body::sized`: all plaintext stays in a
/// bounded 64 KiB buffer and file corruption turns the request into an error.
pub struct AttachmentReader {
    file: File,
    capture_id: String,
    descriptor: AttachmentDescriptor,
    key: Zeroizing<[u8; 32]>,
    base_nonce: [u8; 24],
    descriptor_digest: [u8; 32],
    chunk_size: usize,
    expected_size: u64,
    chunk_index: u64,
    produced: u64,
    sha256: sha2::Sha256,
    buffer: Zeroizing<Vec<u8>>,
    offset: usize,
    finished: bool,
}

pub(crate) fn attachment_root(spool_parent: &Path) -> PathBuf {
    spool_parent.join("capture-attachments")
}

pub(crate) fn ensure_layout(root: &Path) -> Result<()> {
    ensure_private_directory(root)?;
    ensure_private_directory(&root.join(".staging"))?;
    ensure_private_directory(&root.join("blobs"))
}

pub(crate) fn stage_from_reader<R: Read>(
    root: &Path,
    key: &EncryptionKey,
    capture_id: &str,
    descriptor: &AttachmentDescriptor,
    reader: &mut R,
) -> Result<StagedAttachment> {
    ensure_layout(root)?;
    validate_attachment_descriptor(descriptor)?;
    let descriptor_digest = attachment_descriptor_digest(descriptor)?;
    let storage_name = uuid::Uuid::now_v7().to_string();
    let staged_name = format!("{storage_name}.part");
    let staged_path = staging_path(root, &staged_name)?;
    let mut file = open_private_new_file(&staged_path)?;
    let mut base_nonce = [0_u8; 24];
    getrandom::fill(&mut base_nonce).map_err(|_| CaptureError::StorageUnavailable)?;
    write_header(
        &mut file,
        u32::try_from(CHUNK_BYTES).expect("chunk size fits u32"),
        descriptor.expected_size,
        &base_nonce,
        &descriptor_digest,
    )?;

    let cipher = XChaCha20Poly1305::new(key.as_bytes().into());
    let mut source = Zeroizing::new(vec![0_u8; CHUNK_BYTES]);
    let mut digest = sha2::Sha256::new();
    let mut total = 0_u64;
    let mut chunk_index = 0_u64;
    let result = (|| -> Result<()> {
        loop {
            let read = read_bounded_chunk(reader, &mut source)?;
            if read == 0 {
                break;
            }
            let read_u64 = u64::try_from(read).map_err(|_| CaptureError::StorageUnavailable)?;
            total = total
                .checked_add(read_u64)
                .ok_or(CaptureError::CaptureTooLarge)?;
            if total > descriptor.expected_size || total > MAX_ATTACHMENT_BYTES {
                return Err(CaptureError::CaptureTooLarge);
            }
            let nonce = chunk_nonce(&base_nonce, chunk_index)?;
            let aad = chunk_aad(
                capture_id,
                &descriptor.attachment_id,
                &descriptor_digest,
                chunk_index,
                descriptor.expected_size,
            );
            let nonce_for_cipher =
                XNonce::try_from(nonce.as_slice()).map_err(|_| CaptureError::StorageUnavailable)?;
            let ciphertext = cipher
                .encrypt(
                    &nonce_for_cipher,
                    Payload {
                        msg: &source[..read],
                        aad: &aad,
                    },
                )
                .map_err(|_| CaptureError::StorageUnavailable)?;
            let ciphertext_len =
                u32::try_from(ciphertext.len()).map_err(|_| CaptureError::StorageUnavailable)?;
            file.write_all(&ciphertext_len.to_be_bytes())
                .map_err(|_| CaptureError::StorageUnavailable)?;
            file.write_all(&ciphertext)
                .map_err(|_| CaptureError::StorageUnavailable)?;
            digest.update(&source[..read]);
            chunk_index = chunk_index
                .checked_add(1)
                .ok_or(CaptureError::CaptureTooLarge)?;
        }
        if total != descriptor.expected_size || hex_lower(&digest.finalize()) != descriptor.sha256 {
            return Err(CaptureError::UnreadableCapture);
        }
        file.sync_all()
            .map_err(|_| CaptureError::StorageUnavailable)?;
        Ok(())
    })();
    source.zeroize();
    if result.is_err() {
        let _ = fs::remove_file(&staged_path);
    }
    result?;
    Ok(StagedAttachment {
        storage_name,
        staged_name,
        expected_size: descriptor.expected_size,
        sha256: descriptor.sha256.clone(),
    })
}

pub(crate) fn publish_staged(root: &Path, staged_name: &str, storage_name: &str) -> Result<()> {
    ensure_layout(root)?;
    let staged = staging_path(root, staged_name)?;
    let final_path = blob_path(root, storage_name)?;
    if final_path
        .try_exists()
        .map_err(|_| CaptureError::StorageUnavailable)?
    {
        return Err(CaptureError::StorageUnavailable);
    }
    validate_private_regular_file(&staged)?;
    fs::rename(&staged, &final_path).map_err(|_| CaptureError::StorageUnavailable)?;
    validate_private_regular_file(&final_path)?;
    sync_directory(&root.join("blobs"))
}

pub(crate) fn staged_exists(root: &Path, staged_name: &str) -> Result<bool> {
    let path = staging_path(root, staged_name)?;
    if !path
        .try_exists()
        .map_err(|_| CaptureError::StorageUnavailable)?
    {
        return Ok(false);
    }
    validate_private_regular_file(&path)?;
    Ok(true)
}

pub(crate) fn blob_exists(root: &Path, storage_name: &str) -> Result<bool> {
    let path = blob_path(root, storage_name)?;
    if !path
        .try_exists()
        .map_err(|_| CaptureError::StorageUnavailable)?
    {
        return Ok(false);
    }
    validate_private_regular_file(&path)?;
    Ok(true)
}

pub(crate) fn remove_blob(root: &Path, storage_name: &str) -> Result<()> {
    let path = blob_path(root, storage_name)?;
    if !path
        .try_exists()
        .map_err(|_| CaptureError::StorageUnavailable)?
    {
        return Ok(());
    }
    validate_private_regular_file(&path)?;
    fs::remove_file(&path).map_err(|_| CaptureError::StorageUnavailable)?;
    sync_directory(&root.join("blobs"))
}

/// Removes a pre-publication encrypted staging artifact only after its owning
/// capture has crossed an explicit destructive boundary. The caller supplies
/// the persisted opaque staging name; this function validates it and refuses
/// symlinks instead of accepting an arbitrary path.
pub(crate) fn remove_staged(root: &Path, staged_name: &str) -> Result<()> {
    let path = staging_path(root, staged_name)?;
    if !path
        .try_exists()
        .map_err(|_| CaptureError::StorageUnavailable)?
    {
        return Ok(());
    }
    validate_private_regular_file(&path)?;
    fs::remove_file(&path).map_err(|_| CaptureError::StorageUnavailable)?;
    sync_directory(&root.join(".staging"))
}

pub(crate) fn open_reader(
    root: &Path,
    key: &EncryptionKey,
    capture_id: &str,
    descriptor: AttachmentDescriptor,
    storage_name: &str,
) -> Result<AttachmentReader> {
    validate_attachment_descriptor(&descriptor)?;
    let path = blob_path(root, storage_name)?;
    validate_private_regular_file(&path)?;
    let mut file = open_private_readonly(&path)?;
    let (chunk_size, expected_size, base_nonce, descriptor_digest) = read_header(&mut file)?;
    if expected_size != descriptor.expected_size
        || descriptor_digest != attachment_descriptor_digest(&descriptor)?
        || chunk_size == 0
        || usize::try_from(chunk_size)
            .ok()
            .is_none_or(|value| value > CHUNK_BYTES)
    {
        return Err(CaptureError::UnreadableCapture);
    }
    Ok(AttachmentReader {
        file,
        capture_id: capture_id.to_owned(),
        descriptor,
        key: Zeroizing::new(*key.as_bytes()),
        base_nonce,
        descriptor_digest,
        chunk_size: usize::try_from(chunk_size).map_err(|_| CaptureError::UnreadableCapture)?,
        expected_size,
        chunk_index: 0,
        produced: 0,
        sha256: sha2::Sha256::new(),
        buffer: Zeroizing::new(Vec::new()),
        offset: 0,
        finished: false,
    })
}

impl Read for AttachmentReader {
    fn read(&mut self, out: &mut [u8]) -> std::io::Result<usize> {
        if out.is_empty() {
            return Ok(0);
        }
        if self.offset == self.buffer.len() && !self.finished {
            self.load_next_chunk().map_err(io_error)?;
        }
        if self.offset == self.buffer.len() {
            return Ok(0);
        }
        let amount = out.len().min(self.buffer.len() - self.offset);
        out[..amount].copy_from_slice(&self.buffer[self.offset..self.offset + amount]);
        self.offset += amount;
        Ok(amount)
    }
}

impl AttachmentReader {
    fn load_next_chunk(&mut self) -> Result<()> {
        self.buffer.zeroize();
        self.buffer.clear();
        self.offset = 0;
        if self.produced == self.expected_size {
            let mut extra = [0_u8; 1];
            if self
                .file
                .read(&mut extra)
                .map_err(|_| CaptureError::UnreadableCapture)?
                != 0
            {
                return Err(CaptureError::UnreadableCapture);
            }
            if hex_lower(&self.sha256.clone().finalize()) != self.descriptor.sha256 {
                return Err(CaptureError::UnreadableCapture);
            }
            self.finished = true;
            return Ok(());
        }
        let mut length = [0_u8; 4];
        self.file
            .read_exact(&mut length)
            .map_err(|_| CaptureError::UnreadableCapture)?;
        let ciphertext_len = usize::try_from(u32::from_be_bytes(length))
            .map_err(|_| CaptureError::UnreadableCapture)?;
        if ciphertext_len <= TAG_LEN || ciphertext_len > self.chunk_size + TAG_LEN {
            return Err(CaptureError::UnreadableCapture);
        }
        let mut ciphertext = Zeroizing::new(vec![0_u8; ciphertext_len]);
        self.file
            .read_exact(&mut ciphertext)
            .map_err(|_| CaptureError::UnreadableCapture)?;
        let nonce = chunk_nonce(&self.base_nonce, self.chunk_index)?;
        let aad = chunk_aad(
            &self.capture_id,
            &self.descriptor.attachment_id,
            &self.descriptor_digest,
            self.chunk_index,
            self.expected_size,
        );
        let cipher = XChaCha20Poly1305::new((&*self.key).into());
        let nonce_for_cipher =
            XNonce::try_from(nonce.as_slice()).map_err(|_| CaptureError::UnreadableCapture)?;
        let plaintext = cipher
            .decrypt(
                &nonce_for_cipher,
                Payload {
                    msg: &ciphertext,
                    aad: &aad,
                },
            )
            .map_err(|_| CaptureError::UnreadableCapture)?;
        ciphertext.zeroize();
        if plaintext.is_empty()
            || plaintext.len() > self.chunk_size
            || self
                .produced
                .checked_add(
                    u64::try_from(plaintext.len()).map_err(|_| CaptureError::UnreadableCapture)?,
                )
                .is_none_or(|total| total > self.expected_size)
        {
            return Err(CaptureError::UnreadableCapture);
        }
        self.produced +=
            u64::try_from(plaintext.len()).map_err(|_| CaptureError::UnreadableCapture)?;
        self.sha256.update(&plaintext);
        self.buffer = Zeroizing::new(plaintext);
        self.chunk_index = self
            .chunk_index
            .checked_add(1)
            .ok_or(CaptureError::UnreadableCapture)?;
        Ok(())
    }
}

fn read_bounded_chunk<R: Read>(reader: &mut R, buffer: &mut [u8]) -> Result<usize> {
    let mut read = 0;
    loop {
        let current = reader
            .read(&mut buffer[read..])
            .map_err(|_| CaptureError::StorageUnavailable)?;
        if current == 0 || read + current == buffer.len() {
            return Ok(read + current);
        }
        read += current;
    }
}

fn write_header(
    file: &mut File,
    chunk_size: u32,
    expected_size: u64,
    base_nonce: &[u8; 24],
    descriptor_digest: &[u8; 32],
) -> Result<()> {
    file.write_all(MAGIC)
        .and_then(|_| file.write_all(&[VERSION]))
        .and_then(|_| file.write_all(&chunk_size.to_be_bytes()))
        .and_then(|_| file.write_all(&expected_size.to_be_bytes()))
        .and_then(|_| file.write_all(base_nonce))
        .and_then(|_| file.write_all(descriptor_digest))
        .map_err(|_| CaptureError::StorageUnavailable)
}

fn read_header(file: &mut File) -> Result<(u32, u64, [u8; 24], [u8; 32])> {
    let mut header = [0_u8; HEADER_LEN];
    file.read_exact(&mut header)
        .map_err(|_| CaptureError::UnreadableCapture)?;
    if &header[..4] != MAGIC || header[4] != VERSION {
        return Err(CaptureError::UnreadableCapture);
    }
    let chunk_size = u32::from_be_bytes(
        header[5..9]
            .try_into()
            .map_err(|_| CaptureError::UnreadableCapture)?,
    );
    let expected_size = u64::from_be_bytes(
        header[9..17]
            .try_into()
            .map_err(|_| CaptureError::UnreadableCapture)?,
    );
    let mut nonce = [0_u8; 24];
    nonce.copy_from_slice(&header[17..41]);
    let mut descriptor_digest = [0_u8; 32];
    descriptor_digest.copy_from_slice(&header[41..73]);
    Ok((chunk_size, expected_size, nonce, descriptor_digest))
}

fn chunk_nonce(base: &[u8; 24], index: u64) -> Result<[u8; 24]> {
    let mut nonce = *base;
    let counter = index.to_be_bytes();
    for (target, source) in nonce[16..].iter_mut().zip(counter) {
        *target ^= source;
    }
    Ok(nonce)
}

fn chunk_aad(
    capture_id: &str,
    attachment_id: &str,
    descriptor_digest: &[u8; 32],
    index: u64,
    expected_size: u64,
) -> Vec<u8> {
    let mut aad = Vec::with_capacity(
        AAD_DOMAIN.len() + capture_id.len() + attachment_id.len() + descriptor_digest.len() + 16,
    );
    aad.extend_from_slice(AAD_DOMAIN);
    aad.extend_from_slice(capture_id.as_bytes());
    aad.push(0);
    aad.extend_from_slice(attachment_id.as_bytes());
    aad.push(0);
    aad.extend_from_slice(descriptor_digest);
    aad.extend_from_slice(&index.to_be_bytes());
    aad.extend_from_slice(&expected_size.to_be_bytes());
    aad
}

fn staging_path(root: &Path, name: &str) -> Result<PathBuf> {
    valid_storage_name(name, true)?;
    Ok(root.join(".staging").join(name))
}

fn blob_path(root: &Path, name: &str) -> Result<PathBuf> {
    valid_storage_name(name, false)?;
    Ok(root.join("blobs").join(format!("{name}.ccat")))
}

fn valid_storage_name(name: &str, staged: bool) -> Result<()> {
    let candidate = name.strip_suffix(".part").unwrap_or(name);
    if candidate.len() != 36
        || !uuid::Uuid::parse_str(candidate)
            .map(|uuid| uuid.get_version_num() == 7 && uuid.to_string() == candidate)
            .unwrap_or(false)
        || (staged && !name.ends_with(".part"))
        || (!staged && name.ends_with(".part"))
    {
        return Err(CaptureError::StorageUnavailable);
    }
    Ok(())
}

fn ensure_private_directory(path: &Path) -> Result<()> {
    match fs::symlink_metadata(path) {
        Ok(metadata) => {
            if metadata.file_type().is_symlink() || !metadata.is_dir() {
                return Err(CaptureError::StorageUnavailable);
            }
        }
        Err(error) if error.kind() == std::io::ErrorKind::NotFound => {
            match fs::create_dir(path) {
                Ok(()) => {}
                // Concurrent first open is serialized for SQLite/key creation,
                // but the private blob directory is established just before
                // that lock. A sibling opener winning this mkdir is harmless;
                // re-stat it below and still reject symlinks or wrong types.
                Err(error) if error.kind() == std::io::ErrorKind::AlreadyExists => {}
                Err(_) => return Err(CaptureError::StorageUnavailable),
            }
            let metadata =
                fs::symlink_metadata(path).map_err(|_| CaptureError::StorageUnavailable)?;
            if metadata.file_type().is_symlink() || !metadata.is_dir() {
                return Err(CaptureError::StorageUnavailable);
            }
        }
        Err(_) => return Err(CaptureError::StorageUnavailable),
    }
    #[cfg(unix)]
    {
        fs::set_permissions(path, fs::Permissions::from_mode(0o700))
            .map_err(|_| CaptureError::StorageUnavailable)?;
        if fs::metadata(path)
            .map_err(|_| CaptureError::StorageUnavailable)?
            .permissions()
            .mode()
            & 0o077
            != 0
        {
            return Err(CaptureError::StorageUnavailable);
        }
    }
    Ok(())
}

fn open_private_new_file(path: &Path) -> Result<File> {
    let mut options = OpenOptions::new();
    options.write(true).create_new(true);
    #[cfg(unix)]
    options.mode(0o600).custom_flags(
        i32::try_from(rustix::fs::OFlags::NOFOLLOW.bits()).expect("O_NOFOLLOW fits i32"),
    );
    let file = options
        .open(path)
        .map_err(|_| CaptureError::StorageUnavailable)?;
    secure_file(path)?;
    Ok(file)
}

fn open_private_readonly(path: &Path) -> Result<File> {
    let mut options = OpenOptions::new();
    options.read(true);
    #[cfg(unix)]
    options.custom_flags(
        i32::try_from(rustix::fs::OFlags::NOFOLLOW.bits()).expect("O_NOFOLLOW fits i32"),
    );
    options
        .open(path)
        .map_err(|_| CaptureError::UnreadableCapture)
}

fn validate_private_regular_file(path: &Path) -> Result<()> {
    let metadata = fs::symlink_metadata(path).map_err(|_| CaptureError::UnreadableCapture)?;
    if metadata.file_type().is_symlink() || !metadata.is_file() {
        return Err(CaptureError::UnreadableCapture);
    }
    #[cfg(unix)]
    if metadata.permissions().mode() & 0o077 != 0 {
        return Err(CaptureError::UnreadableCapture);
    }
    Ok(())
}

fn secure_file(path: &Path) -> Result<()> {
    #[cfg(unix)]
    fs::set_permissions(path, fs::Permissions::from_mode(0o600))
        .map_err(|_| CaptureError::StorageUnavailable)?;
    #[cfg(not(unix))]
    let _ = path;
    Ok(())
}

fn sync_directory(path: &Path) -> Result<()> {
    #[cfg(unix)]
    File::open(path)
        .and_then(|directory| directory.sync_all())
        .map_err(|_| CaptureError::StorageUnavailable)?;
    #[cfg(not(unix))]
    let _ = path;
    Ok(())
}

fn hex_lower(bytes: &[u8]) -> String {
    let mut value = String::with_capacity(bytes.len() * 2);
    for byte in bytes {
        use std::fmt::Write as _;
        let _ = write!(&mut value, "{byte:02x}");
    }
    value
}

fn io_error(error: CaptureError) -> std::io::Error {
    std::io::Error::new(std::io::ErrorKind::InvalidData, error.to_string())
}

#[cfg(test)]
mod tests {
    use std::io::{Cursor, Read};

    use sha2::Digest;

    use super::*;
    use crate::{capture::AttachmentRole, key_store::EncryptionKey};

    const CAPTURE_ID: &str = "01993a2c-0d40-7000-9000-000000000101";
    const ATTACHMENT_ID: &str = "01993a2c-0d40-7000-9000-000000000102";

    fn descriptor(bytes: &[u8]) -> AttachmentDescriptor {
        AttachmentDescriptor {
            attachment_id: ATTACHMENT_ID.to_owned(),
            role: AttachmentRole::Screenshot,
            media_type: "image/png".to_owned(),
            expected_size: u64::try_from(bytes.len()).expect("test length"),
            sha256: hex_lower(&sha2::Sha256::digest(bytes)),
            filename: Some("private.png".to_owned()),
            dimensions: Some(crate::capture::AttachmentDimensions {
                width: 2,
                height: 2,
            }),
            duration_ms: None,
        }
    }

    #[test]
    fn chunked_blob_is_encrypted_bound_and_streams_exact_bytes() {
        let directory = tempfile::tempdir().expect("tempdir");
        let root = attachment_root(directory.path());
        let bytes = [b"PNG-SENTINEL-PRIVATE".as_slice(), &vec![7_u8; 70_000]].concat();
        let key = EncryptionKey::from_bytes(&[8_u8; 32]).expect("key");
        let descriptor = descriptor(&bytes);
        let staged = stage_from_reader(
            &root,
            &key,
            CAPTURE_ID,
            &descriptor,
            &mut Cursor::new(bytes.clone()),
        )
        .expect("stage");
        publish_staged(&root, &staged.staged_name, &staged.storage_name).expect("publish");
        let blob = blob_path(&root, &staged.storage_name).expect("blob path");
        let on_disk = fs::read(&blob).expect("read encrypted blob");
        assert!(
            !on_disk
                .windows(b"PNG-SENTINEL-PRIVATE".len())
                .any(|part| part == b"PNG-SENTINEL-PRIVATE")
        );
        let mut reader = open_reader(&root, &key, CAPTURE_ID, descriptor, &staged.storage_name)
            .expect("open reader");
        let mut recovered = Vec::new();
        reader.read_to_end(&mut recovered).expect("stream");
        assert_eq!(recovered, bytes);
    }

    #[test]
    fn wrong_key_corruption_and_capture_substitution_fail_closed() {
        let directory = tempfile::tempdir().expect("tempdir");
        let root = attachment_root(directory.path());
        let bytes = b"private audio sentinel".to_vec();
        let key = EncryptionKey::from_bytes(&[8_u8; 32]).expect("key");
        let descriptor = AttachmentDescriptor {
            role: AttachmentRole::Audio,
            media_type: "audio/ogg".to_owned(),
            duration_ms: Some(10),
            ..descriptor(&bytes)
        };
        let staged = stage_from_reader(
            &root,
            &key,
            CAPTURE_ID,
            &descriptor,
            &mut Cursor::new(bytes),
        )
        .expect("stage");
        publish_staged(&root, &staged.staged_name, &staged.storage_name).expect("publish");
        let wrong = EncryptionKey::from_bytes(&[9_u8; 32]).expect("wrong key");
        assert!(
            open_reader(
                &root,
                &wrong,
                CAPTURE_ID,
                descriptor.clone(),
                &staged.storage_name
            )
            .and_then(|mut reader| {
                let mut output = Vec::new();
                reader
                    .read_to_end(&mut output)
                    .map_err(|_| CaptureError::UnreadableCapture)
            })
            .is_err()
        );
        assert!(
            open_reader(
                &root,
                &key,
                "01993a2c-0d40-7000-9000-000000000103",
                descriptor.clone(),
                &staged.storage_name,
            )
            .and_then(|mut reader| {
                let mut output = Vec::new();
                reader
                    .read_to_end(&mut output)
                    .map_err(|_| CaptureError::UnreadableCapture)
            })
            .is_err()
        );
        let path = blob_path(&root, &staged.storage_name).expect("blob path");
        let mut corrupted = fs::read(&path).expect("read blob");
        *corrupted.last_mut().expect("nonempty") ^= 1;
        fs::write(&path, corrupted).expect("corrupt blob");
        assert!(
            open_reader(&root, &key, CAPTURE_ID, descriptor, &staged.storage_name)
                .and_then(|mut reader| {
                    let mut output = Vec::new();
                    reader
                        .read_to_end(&mut output)
                        .map_err(|_| CaptureError::UnreadableCapture)
                })
                .is_err()
        );
    }

    #[cfg(unix)]
    #[test]
    fn symlinked_blob_is_rejected() {
        use std::os::unix::fs::symlink;

        let directory = tempfile::tempdir().expect("tempdir");
        let root = attachment_root(directory.path());
        ensure_layout(&root).expect("layout");
        let bytes = b"private png";
        let descriptor = descriptor(bytes);
        let storage_name = "01993a2c-0d40-7000-9000-000000000103";
        let target = directory.path().join("outside");
        fs::write(&target, bytes).expect("target");
        symlink(&target, blob_path(&root, storage_name).expect("blob path")).expect("link");
        let key = EncryptionKey::from_bytes(&[8_u8; 32]).expect("key");
        assert!(matches!(
            open_reader(&root, &key, CAPTURE_ID, descriptor, storage_name),
            Err(CaptureError::UnreadableCapture)
        ));
    }
}
