use super::*;
use serde::Serialize;

#[derive(Serialize)]
#[serde(rename_all = "camelCase")]
pub struct CaptureConnectionStatus {
    pub state: &'static str,
    pub recovery_profile: Option<&'static str>,
    pub base_url: Option<String>,
    pub active_profile: Option<ConnectionProfile>,
    pub profiles: Vec<ConnectionProfile>,
    pub pending_count: u64,
    pub unassigned_count: u64,
    pub attention_count: u64,
    pub accepted_count: u64,
    pub unsupported_count: u64,
}

pub struct LocalCaptureMedia {
    pub descriptor: AttachmentDescriptor,
    pub reader: AttachmentReader,
}

#[derive(Serialize)]
#[serde(rename_all = "camelCase")]
pub struct CaptureStorageStatus {
    pub database_bytes: u64,
    pub encrypted_media_bytes: u64,
    pub original_media_bytes: u64,
    pub retained_audio_bytes: u64,
}

impl<K: KeyProvider> Spool<K> {
    pub fn destination_for_capture(&self, capture_id: &str) -> Result<CaptureDestination> {
        validate_capture_id(capture_id)?;
        self.connection.query_row(
            "SELECT d.capture_id,d.profile_id,d.state,d.error_code,d.note_id,d.note_version,d.task_id,d.request_digest,d.next_retry_at_ms
             FROM capture_destinations d JOIN captures c USING(capture_id)
             WHERE c.capture_id=?1 AND c.device_id=?2 AND c.deleted_at_ms IS NULL",
            params![capture_id,self.device_id], |row| Ok(CaptureDestination {
                capture_id: row.get(0)?, profile_id: row.get(1)?, state: row.get(2)?,
                error_code: row.get(3)?, note_id: row.get::<_, Option<String>>(4)?.and_then(|value| value.parse().ok()), note_version: row.get::<_, Option<String>>(5)?.and_then(|value| value.parse().ok()),
                task_id: row.get::<_, Option<String>>(6)?.filter(|value| !value.is_empty()).and_then(|value| value.parse().ok()),
                request_digest: row.get(7)?, next_retry_at_ms: row.get(8)?,
            }),
        ).map_err(|_| CaptureError::CaptureNotFound)
    }

    pub fn capture_connection_status(&self) -> Result<CaptureConnectionStatus> {
        let profiles = self.connection_profiles()?;
        let active_profile = self.active_connection_profile()?;
        let mut status = CaptureConnectionStatus {
            recovery_profile: crate::recovery_profile::selected()?,
            state: if active_profile.is_some() {
                "paired"
            } else {
                "unpaired"
            },
            base_url: active_profile
                .as_ref()
                .map(|profile| profile.rest_root.clone()),
            active_profile,
            profiles,
            pending_count: 0,
            unassigned_count: 0,
            attention_count: 0,
            accepted_count: 0,
            unsupported_count: 0,
        };
        let mut statement = self.connection.prepare(
            "SELECT d.state,COUNT(*) FROM capture_destinations d JOIN captures c USING(capture_id)
             WHERE c.device_id=?1 AND c.deleted_at_ms IS NULL
               AND NOT EXISTS (SELECT 1 FROM ordinary_draft_screenshots AS b WHERE b.capture_id = c.capture_id)
             GROUP BY d.state",
        ).map_err(|_| CaptureError::StorageUnavailable)?;
        let counts = statement
            .query_map([&self.device_id], |row| {
                Ok((row.get::<_, String>(0)?, row.get::<_, i64>(1)?))
            })
            .map_err(|_| CaptureError::StorageUnavailable)?;
        for count in counts {
            let (state, count) = count.map_err(|_| CaptureError::StorageUnavailable)?;
            let count = u64::try_from(count).map_err(|_| CaptureError::StorageUnavailable)?;
            match state.as_str() {
                "queued" | "uploading" => status.pending_count += count,
                "protected_local" => status.unassigned_count += count,
                "needs_attention" => status.attention_count += count,
                "accepted" => status.accepted_count += count,
                _ => return Err(CaptureError::StorageUnavailable),
            }
        }
        status.unsupported_count = status.attention_count;
        Ok(status)
    }

    /// Opaque capture-owned asset IDs grant bounded local decryption, never a
    /// path. The returned reader authenticates chunks outside the spool mutex.
    pub fn local_capture_media(
        &self,
        capture_id: &str,
        asset_id: &str,
    ) -> Result<LocalCaptureMedia> {
        validate_capture_id(asset_id)?;
        let capture = self.get_capture(capture_id)?;
        let descriptor = capture
            .attachment_capture
            .ok_or(CaptureError::CaptureNotFound)?
            .attachments
            .into_iter()
            .find(|asset| asset.attachment_id == asset_id)
            .ok_or(CaptureError::CaptureNotFound)?;
        if !matches!(
            descriptor.media_type.as_str(),
            "audio/wav" | "image/png" | "image/jpeg" | "image/webp"
        ) {
            return Err(CaptureError::UnreadableCapture);
        }
        let storage_name: String = self.connection.query_row(
            "SELECT storage_name FROM capture_attachments WHERE capture_id=?1 AND attachment_id=?2 AND state='ready'",
            params![capture_id,asset_id], |row| row.get(0),
        ).map_err(|_| CaptureError::CaptureNotFound)?;
        let reader = open_reader(
            &self.attachment_root,
            &self.key,
            capture_id,
            descriptor.clone(),
            &storage_name,
        )?;
        Ok(LocalCaptureMedia { descriptor, reader })
    }

    pub fn capture_storage_status(&self) -> Result<CaptureStorageStatus> {
        let original_media_bytes = self.connection.query_row(
            "SELECT COALESCE(SUM(a.expected_size),0) FROM capture_attachments a JOIN captures c USING(capture_id) WHERE c.deleted_at_ms IS NULL",
            [], |row| row.get::<_, i64>(0),
        ).map_err(|_| CaptureError::StorageUnavailable)?;
        let original_media_bytes =
            u64::try_from(original_media_bytes).map_err(|_| CaptureError::StorageUnavailable)?;
        let mut database_bytes = 0;
        for suffix in ["", "-wal", "-shm"] {
            let mut path = self.path.as_os_str().to_os_string();
            path.push(suffix);
            match fs::symlink_metadata(PathBuf::from(path)) {
                Ok(metadata) if metadata.is_file() && !metadata.file_type().is_symlink() => {
                    database_bytes += metadata.len()
                }
                Err(error) if error.kind() == std::io::ErrorKind::NotFound => {}
                _ => return Err(CaptureError::StorageUnavailable),
            }
        }
        Ok(CaptureStorageStatus {
            database_bytes,
            encrypted_media_bytes: directory_bytes(&self.attachment_root, &mut 0, 0)?,
            original_media_bytes,
            retained_audio_bytes: directory_bytes(
                &self
                    .path
                    .parent()
                    .ok_or(CaptureError::StorageUnavailable)?
                    .join("audio-recordings"),
                &mut 0,
                0,
            )?,
        })
    }

    pub fn remove_accepted_local_capture(&mut self, capture_id: &str) -> Result<DeleteReceipt> {
        let accepted: bool = self.connection.query_row(
            "SELECT EXISTS(SELECT 1 FROM capture_destinations WHERE capture_id=?1 AND state='accepted' AND request_digest IS NOT NULL AND ((note_id IS NOT NULL AND note_version IS NOT NULL) OR task_id IS NOT NULL))",
            [capture_id], |row| row.get(0),
        ).map_err(|_| CaptureError::StorageUnavailable)?;
        if !accepted {
            return Err(CaptureError::CaptureDeliveryInProgress);
        }
        self.delete_capture(capture_id)
    }
}

fn directory_bytes(path: &Path, visited: &mut usize, depth: usize) -> Result<u64> {
    if depth > 8 {
        return Err(CaptureError::StorageUnavailable);
    }
    match fs::symlink_metadata(path) {
        Err(error) if error.kind() == std::io::ErrorKind::NotFound => return Ok(0),
        Ok(metadata) if metadata.is_dir() && !metadata.file_type().is_symlink() => {}
        _ => return Err(CaptureError::StorageUnavailable),
    }
    let mut bytes = 0_u64;
    for entry in fs::read_dir(path).map_err(|_| CaptureError::StorageUnavailable)? {
        *visited += 1;
        if *visited > 200_000 {
            return Err(CaptureError::StorageUnavailable);
        }
        let entry = entry.map_err(|_| CaptureError::StorageUnavailable)?;
        let metadata =
            fs::symlink_metadata(entry.path()).map_err(|_| CaptureError::StorageUnavailable)?;
        if metadata.file_type().is_symlink() {
            return Err(CaptureError::StorageUnavailable);
        }
        bytes = bytes
            .checked_add(if metadata.is_dir() {
                directory_bytes(&entry.path(), visited, depth + 1)?
            } else if metadata.is_file() {
                metadata.len()
            } else {
                return Err(CaptureError::StorageUnavailable);
            })
            .ok_or(CaptureError::StorageUnavailable)?;
    }
    Ok(bytes)
}
