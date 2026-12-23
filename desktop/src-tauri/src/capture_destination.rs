use super::*;
use serde::{Deserialize, Serialize};
use sha2::{Digest, Sha256};

const MAX_PROFILES: usize = 16;
const MAX_MANIFEST_BYTES: usize = 128 * 1024;
const PROFILE_DOMAIN: &str = "pandatask-capture:connection-profile:v1";
const REQUEST_DOMAIN: &str = "pandatask-capture:frozen-request:v1";
const RETRYABLE_ERRORS: &[&str] = &[
    "network_unavailable",
    "server_unavailable",
    "credential_unavailable",
    "authentication_required",
    "rate_limited",
    "upload_incomplete",
    "parent_pending",
    "storage_unavailable",
    "transport_unavailable",
    "upgrade_required",
    // Terminal for the automatic loop (no retry deadline is persisted);
    // a manual retry requeues it once in case the server was at fault.
    "request_rejected",
];

#[derive(Clone, Serialize, Deserialize, PartialEq, Eq)]
#[serde(rename_all = "camelCase")]
pub struct ConnectionProfile {
    pub profile_id: String,
    pub rest_root: String,
    pub actor_user_id: u64,
    pub username: String,
}

impl std::fmt::Debug for ConnectionProfile {
    fn fmt(&self, f: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        f.write_str("ConnectionProfile([protected destination])")
    }
}

#[derive(Clone, Debug, Serialize, PartialEq, Eq)]
#[serde(rename_all = "camelCase")]
pub struct CaptureDestination {
    pub capture_id: String,
    pub profile_id: Option<String>,
    pub state: String,
    pub error_code: Option<String>,
    pub note_id: Option<u64>,
    pub note_version: Option<u64>,
    pub task_id: Option<u64>,
    pub request_digest: Option<String>,
    pub next_retry_at_ms: Option<i64>,
}

pub struct PendingCaptureDelivery {
    pub destination: CaptureDestination,
    pub profile: ConnectionProfile,
    pub capture: DecryptedCapture,
    pub manifest: Option<Zeroizing<Vec<u8>>>,
    pub parent_capture_id: Option<String>,
    pub parent_receipt: Option<(u64, u64)>,
}

impl<K: KeyProvider> Spool<K> {
    pub fn save_connection_profile(
        &mut self,
        rest_root: &str,
        actor_user_id: u64,
        username: &str,
    ) -> Result<ConnectionProfile> {
        let profile_id = self
            .connection_profile_for(rest_root, actor_user_id)?
            .map(|profile| profile.profile_id)
            .unwrap_or_else(|| Uuid::now_v7().to_string());
        self.save_connection_profile_with_id(&profile_id, rest_root, actor_user_id, username)
    }

    /// Save a profile under a caller-supplied ID. The delivery connect flow
    /// stores the app password under this ID before the row exists, so a
    /// failure cannot leave a profile without its credential.
    pub fn save_connection_profile_with_id(
        &mut self,
        profile_id: &str,
        rest_root: &str,
        actor_user_id: u64,
        username: &str,
    ) -> Result<ConnectionProfile> {
        validate_capture_id(profile_id)?;
        let rest_root = canonical_rest_root(rest_root)?;
        if actor_user_id == 0 || username.is_empty() || username.chars().any(char::is_control) {
            return Err(CaptureError::StorageUnavailable);
        }
        let transaction = self
            .connection
            .transaction_with_behavior(TransactionBehavior::Immediate)
            .map_err(storage_error)?;
        let profiles = read_profiles(&transaction, &self.key)?;
        let existing = profiles.iter().find(|profile| {
            profile.rest_root == rest_root && profile.actor_user_id == actor_user_id
        });
        if existing.is_none() && profiles.len() >= MAX_PROFILES {
            return Err(CaptureError::StorageUnavailable);
        }
        if existing.is_some_and(|profile| profile.profile_id != profile_id) {
            return Err(CaptureError::StorageUnavailable);
        }
        let profile = ConnectionProfile {
            profile_id: profile_id.to_owned(),
            rest_root,
            actor_user_id,
            username: username.to_owned(),
        };
        let plaintext = Zeroizing::new(serde_json::to_vec(&profile).map_err(storage_error)?);
        let encrypted = encrypt_bytes(&self.key, &profile_aad(&profile.profile_id), &plaintext)?;
        transaction.execute(
            "INSERT INTO capture_connection_profiles
             (profile_id, payload_version, payload_nonce, payload_ciphertext)
             VALUES (?1, ?2, ?3, ?4)
             ON CONFLICT(profile_id) DO UPDATE SET payload_version = excluded.payload_version,
                 payload_nonce = excluded.payload_nonce, payload_ciphertext = excluded.payload_ciphertext",
            params![profile.profile_id, encrypted.version, encrypted.nonce, encrypted.ciphertext],
        ).map_err(storage_error)?;
        transaction.commit().map_err(storage_error)?;
        Ok(profile)
    }

    pub fn select_connection_profile(&mut self, profile_id: Option<&str>) -> Result<()> {
        if let Some(profile_id) = profile_id {
            validate_capture_id(profile_id)?;
            read_profile(&self.connection, &self.key, profile_id)?;
        }
        self.connection
            .execute(
                "INSERT INTO capture_active_profile (singleton, profile_id) VALUES (1, ?1)
             ON CONFLICT(singleton) DO UPDATE SET profile_id = excluded.profile_id",
                [profile_id],
            )
            .map_err(storage_error)?;
        Ok(())
    }

    pub fn connection_profiles(&self) -> Result<Vec<ConnectionProfile>> {
        read_profiles(&self.connection, &self.key)
    }

    pub fn connection_profile_for(
        &self,
        rest_root: &str,
        actor_user_id: u64,
    ) -> Result<Option<ConnectionProfile>> {
        let rest_root = canonical_rest_root(rest_root)?;
        Ok(read_profiles(&self.connection, &self.key)?
            .into_iter()
            .find(|profile| {
                profile.rest_root == rest_root && profile.actor_user_id == actor_user_id
            }))
    }

    pub fn active_connection_profile(&self) -> Result<Option<ConnectionProfile>> {
        let profile_id: Option<String> = self
            .connection
            .query_row(
                "SELECT profile_id FROM capture_active_profile WHERE singleton = 1",
                [],
                |row| row.get(0),
            )
            .optional()
            .map_err(storage_error)?
            .flatten();
        profile_id
            .map(|id| read_profile(&self.connection, &self.key, &id))
            .transpose()
    }

    pub fn assign_capture_destination(&mut self, capture_id: &str, profile_id: &str) -> Result<()> {
        validate_capture_id(capture_id)?;
        validate_capture_id(profile_id)?;
        let transaction = self
            .connection
            .transaction_with_behavior(TransactionBehavior::Immediate)
            .map_err(storage_error)?;
        read_profile(&transaction, &self.key, profile_id)?;
        require_capture(&transaction, capture_id, &self.device_id)?;
        let mut statement = transaction.prepare(
            "WITH RECURSIVE related(capture_id) AS (
                 SELECT ?1
                 UNION
                 SELECT CASE WHEN r.parent_capture_id = related.capture_id
                             THEN r.child_capture_id ELSE r.parent_capture_id END
                 FROM capture_relations AS r JOIN related
                   ON r.parent_capture_id = related.capture_id OR r.child_capture_id = related.capture_id
             ) SELECT c.capture_id FROM related JOIN captures AS c USING (capture_id)
               WHERE c.deleted_at_ms IS NULL AND c.device_id = ?2",
        ).map_err(storage_error)?;
        let group = statement
            .query_map(params![capture_id, self.device_id], |row| {
                row.get::<_, String>(0)
            })
            .map_err(storage_error)?
            .collect::<std::result::Result<Vec<_>, _>>()
            .map_err(storage_error)?;
        drop(statement);
        for id in &group {
            ordinary_draft_screenshot::require_unbound(&transaction, id)?;
            let destination = read_destination(&transaction, id)?;
            if destination
                .profile_id
                .as_deref()
                .is_some_and(|bound| bound != profile_id)
            {
                return Err(CaptureError::StorageUnavailable);
            }
        }
        for id in group {
            transaction
                .execute(
                    "UPDATE capture_destinations SET profile_id = ?1, state = 'queued',
                    error_code = NULL, next_retry_at_ms = NULL
                 WHERE capture_id = ?2 AND profile_id IS NULL AND request_digest IS NULL",
                    params![profile_id, id],
                )
                .map_err(storage_error)?;
        }
        transaction.commit().map_err(storage_error)
    }

    pub fn capture_destinations(&self, limit: u32) -> Result<Vec<CaptureDestination>> {
        validate_receipt_limit(limit)?;
        let mut statement = self
            .connection
            .prepare(
                "SELECT d.capture_id, d.profile_id, d.state, d.error_code, d.note_id,
                    d.note_version, d.task_id, d.request_digest, d.next_retry_at_ms
             FROM capture_destinations AS d JOIN captures AS c USING (capture_id)
             WHERE c.device_id = ?1 AND c.deleted_at_ms IS NULL
               AND NOT EXISTS (SELECT 1 FROM ordinary_draft_screenshots AS b WHERE b.capture_id = c.capture_id)
             ORDER BY c.created_at_ms DESC, c.capture_id DESC LIMIT ?2",
            )
            .map_err(storage_error)?;
        statement
            .query_map(params![self.device_id, limit], destination_from_row)
            .map_err(storage_error)?
            .collect::<std::result::Result<Vec<_>, _>>()
            .map_err(storage_error)
    }

    pub fn claim_capture_delivery(&mut self) -> Result<Option<PendingCaptureDelivery>> {
        let timestamp = now_ms()?;
        let transaction = self
            .connection
            .transaction_with_behavior(TransactionBehavior::Immediate)
            .map_err(storage_error)?;
        let mut statement = transaction.prepare(
            "SELECT d.capture_id FROM capture_destinations AS d JOIN captures AS c USING (capture_id)
             WHERE c.device_id = ?1 AND c.deleted_at_ms IS NULL AND d.state = 'queued'
               AND NOT EXISTS (SELECT 1 FROM ordinary_draft_screenshots AS b WHERE b.capture_id = c.capture_id)
               AND (d.next_retry_at_ms IS NULL OR d.next_retry_at_ms <= ?2)
               AND NOT EXISTS (SELECT 1 FROM capture_attachments AS a
                               WHERE a.capture_id = c.capture_id AND a.state = 'staged')
             ORDER BY c.created_at_ms ASC, c.capture_id ASC LIMIT 100",
        ).map_err(storage_error)?;
        let candidates = statement
            .query_map(params![self.device_id, timestamp], |row| {
                row.get::<_, String>(0)
            })
            .map_err(storage_error)?
            .collect::<std::result::Result<Vec<_>, _>>()
            .map_err(storage_error)?;
        drop(statement);
        for capture_id in candidates {
            let mut destination = read_destination(&transaction, &capture_id)?;
            let profile_id = destination
                .profile_id
                .as_deref()
                .ok_or(CaptureError::StorageUnavailable)?;
            // Account authority failures are global and never quarantine captures.
            let profile = read_profile(&transaction, &self.key, profile_id)?;
            let stored = read_capture_by_id(&transaction, &capture_id, &self.device_id)?
                .ok_or(CaptureError::CaptureNotFound)?;
            let payload = match decrypt_capture_payload(&self.key, &stored) {
                Ok(payload) => payload,
                Err(error) if is_record_corruption(&error) => {
                    quarantine(&transaction, &capture_id, LOCAL_CAPTURE_UNREADABLE_ERROR)?;
                    continue;
                }
                Err(error) => return Err(error),
            };
            let manifest = match read_manifest(&transaction, &self.key, &destination) {
                Ok(manifest) => manifest,
                Err(error) if is_record_corruption(&error) => {
                    quarantine(&transaction, &capture_id, LOCAL_CAPTURE_UNREADABLE_ERROR)?;
                    continue;
                }
                Err(error) => return Err(error),
            };
            let parent_capture_id: Option<String> = transaction
                .query_row(
                    "SELECT parent_capture_id FROM capture_relations WHERE child_capture_id = ?1",
                    [&capture_id],
                    |row| row.get(0),
                )
                .optional()
                .map_err(storage_error)?;
            let parent_receipt = if let Some(parent_id) = &parent_capture_id {
                let parent = read_destination(&transaction, parent_id)?;
                if parent.profile_id != destination.profile_id {
                    quarantine(&transaction, &capture_id, "destination_conflict")?;
                    continue;
                }
                if parent.state != "accepted" {
                    transaction.execute(
                        "UPDATE capture_destinations SET error_code = 'parent_pending', next_retry_at_ms = ?1
                         WHERE capture_id = ?2", params![timestamp.saturating_add(1000), capture_id],
                    ).map_err(storage_error)?;
                    continue;
                }
                Some((
                    parent.note_id.ok_or(CaptureError::StorageUnavailable)?,
                    parent
                        .note_version
                        .ok_or(CaptureError::StorageUnavailable)?,
                ))
            } else {
                None
            };
            let changed = transaction
                .execute(
                    "UPDATE capture_destinations SET state = 'uploading', error_code = NULL,
                    next_retry_at_ms = NULL WHERE capture_id = ?1 AND state = 'queued'",
                    [&capture_id],
                )
                .map_err(storage_error)?;
            if changed != 1 {
                return Err(CaptureError::StorageUnavailable);
            }
            destination.state = "uploading".to_owned();
            destination.error_code = None;
            destination.next_retry_at_ms = None;
            transaction.commit().map_err(storage_error)?;
            return Ok(Some(PendingCaptureDelivery {
                destination,
                profile,
                capture: DecryptedCapture {
                    receipt: stored.receipt,
                    text: payload.text,
                    title: payload.title,
                    destination: payload.destination,
                    client_name: payload.client_name,
                    content_format: payload.content_format,
                    browser_selection: payload.browser_selection,
                    source_observation: payload.source_observation,
                    attachment_capture: payload.attachment_capture,
                },
                manifest,
                parent_capture_id,
                parent_receipt,
            }));
        }
        transaction.commit().map_err(storage_error)?;
        Ok(None)
    }

    pub fn freeze_capture_request(
        &mut self,
        capture_id: &str,
        profile_id: &str,
        manifest: &[u8],
    ) -> Result<String> {
        validate_capture_id(capture_id)?;
        validate_capture_id(profile_id)?;
        validate_manifest(capture_id, manifest)?;
        let digest = request_digest(manifest);
        let encrypted = encrypt_bytes(&self.key, &request_aad(capture_id, profile_id), manifest)?;
        let transaction = self
            .connection
            .transaction_with_behavior(TransactionBehavior::Immediate)
            .map_err(storage_error)?;
        require_capture(&transaction, capture_id, &self.device_id)?;
        let destination = read_destination(&transaction, capture_id)?;
        if destination.profile_id.as_deref() != Some(profile_id) {
            return Err(CaptureError::StorageUnavailable);
        }
        if let Some(existing_digest) = &destination.request_digest {
            let existing = read_manifest(&transaction, &self.key, &destination)?
                .ok_or(CaptureError::UnreadableCapture)?;
            if existing_digest != &digest || existing.as_slice() != manifest {
                return Err(CaptureError::StorageUnavailable);
            }
        } else {
            transaction
                .execute(
                    "UPDATE capture_destinations SET request_digest = ?1, manifest_version = ?2,
                    manifest_nonce = ?3, manifest_ciphertext = ?4 WHERE capture_id = ?5",
                    params![
                        digest,
                        encrypted.version,
                        encrypted.nonce,
                        encrypted.ciphertext,
                        capture_id
                    ],
                )
                .map_err(storage_error)?;
        }
        transaction.commit().map_err(storage_error)?;
        Ok(digest)
    }

    pub fn complete_capture_delivery(
        &mut self,
        capture_id: &str,
        profile_id: &str,
        digest: &str,
        note_id: u64,
        note_version: u64,
    ) -> Result<()> {
        self.complete_capture_delivery_with_task(
            capture_id,
            profile_id,
            digest,
            Some(note_id),
            Some(note_version),
            None,
        )
    }

    pub fn complete_capture_delivery_with_task(
        &mut self,
        capture_id: &str,
        profile_id: &str,
        digest: &str,
        note_id: Option<u64>,
        note_version: Option<u64>,
        task_id: Option<u64>,
    ) -> Result<()> {
        validate_capture_id(capture_id)?;
        validate_capture_id(profile_id)?;
        if !valid_digest(digest)
            || note_id.is_some_and(|id| id == 0)
            || note_version.is_some_and(|version| version == 0)
            || task_id == Some(0)
            || note_id.is_some() != note_version.is_some()
            || (note_id.is_none() && task_id.is_none())
        {
            return Err(CaptureError::StorageUnavailable);
        }
        let transaction = self
            .connection
            .transaction_with_behavior(TransactionBehavior::Immediate)
            .map_err(storage_error)?;
        require_capture(&transaction, capture_id, &self.device_id)?;
        let destination = read_destination(&transaction, capture_id)?;
        if destination.profile_id.as_deref() != Some(profile_id)
            || destination.request_digest.as_deref() != Some(digest)
        {
            return Err(CaptureError::StorageUnavailable);
        }
        read_manifest(&transaction, &self.key, &destination)?
            .ok_or(CaptureError::UnreadableCapture)?;
        if destination.state == "accepted" {
            if destination.note_id != note_id
                || destination.note_version != note_version
                || destination.task_id != task_id
            {
                return Err(CaptureError::StorageUnavailable);
            }
        } else {
            transaction
                .execute(
                    "UPDATE capture_destinations SET state = 'accepted', note_id = ?1,
                    note_version = ?2, task_id = ?3, error_code = NULL,
                    next_retry_at_ms = NULL WHERE capture_id = ?4",
                    params![
                        note_id.map(|value| value.to_string()),
                        note_version.map(|value| value.to_string()),
                        task_id.map(|value| value.to_string()),
                        capture_id,
                    ],
                )
                .map_err(storage_error)?;
            transaction
                .execute(
                    "UPDATE captures SET delivery_state = 'sent', updated_at_ms = ?1
                 WHERE capture_id = ?2 AND device_id = ?3 AND deleted_at_ms IS NULL",
                    params![now_ms()?, capture_id, self.device_id],
                )
                .map_err(storage_error)?;
        }
        transaction.commit().map_err(storage_error)
    }

    pub fn defer_capture_delivery(
        &mut self,
        capture_id: &str,
        error_code: &str,
        next_retry_at_ms: Option<i64>,
    ) -> Result<()> {
        validate_capture_id(capture_id)?;
        if error_code.is_empty()
            || error_code.len() > MAX_DELIVERY_ERROR_CODE_BYTES
            || !error_code
                .bytes()
                .all(|byte| byte.is_ascii_lowercase() || byte.is_ascii_digit() || byte == b'_')
            || next_retry_at_ms.is_some_and(|timestamp| timestamp < 0)
        {
            return Err(CaptureError::StorageUnavailable);
        }
        require_capture(&self.connection, capture_id, &self.device_id)?;
        let changed = self
            .connection
            .execute(
                "UPDATE capture_destinations SET state = ?1, error_code = ?2, next_retry_at_ms = ?3
             WHERE capture_id = ?4 AND profile_id IS NOT NULL AND state != 'accepted'",
                params![
                    if next_retry_at_ms.is_some() {
                        "queued"
                    } else {
                        "needs_attention"
                    },
                    error_code,
                    next_retry_at_ms,
                    capture_id
                ],
            )
            .map_err(storage_error)?;
        if changed != 1 {
            return Err(CaptureError::CaptureNotFound);
        }
        Ok(())
    }

    pub fn retry_capture_delivery(&mut self) -> Result<()> {
        let transaction = self
            .connection
            .transaction_with_behavior(TransactionBehavior::Immediate)
            .map_err(storage_error)?;
        for error_code in RETRYABLE_ERRORS {
            transaction.execute(
                "UPDATE capture_destinations SET state = 'queued', error_code = NULL,
                    next_retry_at_ms = NULL WHERE state IN ('needs_attention', 'queued') AND error_code = ?1
                    AND capture_id IN (SELECT capture_id FROM captures WHERE device_id = ?2 AND deleted_at_ms IS NULL)",
                params![error_code, self.device_id],
            ).map_err(storage_error)?;
        }
        transaction.commit().map_err(storage_error)
    }
}

fn storage_error<T>(_error: T) -> CaptureError {
    CaptureError::StorageUnavailable
}

fn profile_aad(profile_id: &str) -> String {
    format!("{PROFILE_DOMAIN}:{profile_id}")
}
fn request_aad(capture_id: &str, profile_id: &str) -> String {
    format!("{REQUEST_DOMAIN}:{profile_id}:{capture_id}")
}

fn canonical_rest_root(input: &str) -> Result<String> {
    if input.chars().any(char::is_control)
        || input.split_once("://").is_some_and(|(_, tail)| {
            tail.split(['/', '?', '#'])
                .next()
                .is_some_and(|authority| authority.contains('@'))
        })
    {
        return Err(CaptureError::StorageUnavailable);
    }
    let mut root = url::Url::parse(input).map_err(storage_error)?;
    if root.query().is_some()
        || root.fragment().is_some()
        || !root.username().is_empty()
        || root.password().is_some()
        || root.host_str().is_none()
        || !root
            .path()
            .trim_end_matches('/')
            .ends_with("/wp-json/pandatask/v1")
    {
        return Err(CaptureError::StorageUnavailable);
    }
    let secure = root.scheme() == "https";
    #[cfg(test)]
    let secure = secure
        || (root.scheme() == "http"
            && root.port().is_some()
            && match root.host() {
                Some(url::Host::Ipv4(address)) => address.is_loopback(),
                Some(url::Host::Ipv6(address)) => address.is_loopback(),
                _ => false,
            });
    if !secure {
        return Err(CaptureError::StorageUnavailable);
    }
    root.set_path(&format!("{}/", root.path().trim_end_matches('/')));
    Ok(root.to_string())
}

fn read_profiles(connection: &Connection, key: &EncryptionKey) -> Result<Vec<ConnectionProfile>> {
    let mut statement = connection
        .prepare("SELECT profile_id FROM capture_connection_profiles ORDER BY profile_id")
        .map_err(storage_error)?;
    let ids = statement
        .query_map([], |row| row.get::<_, String>(0))
        .map_err(storage_error)?
        .collect::<std::result::Result<Vec<_>, _>>()
        .map_err(storage_error)?;
    if ids.len() > MAX_PROFILES {
        return Err(CaptureError::StorageUnavailable);
    }
    ids.iter()
        .map(|id| read_profile(connection, key, id))
        .collect()
}

fn read_profile(
    connection: &Connection,
    key: &EncryptionKey,
    profile_id: &str,
) -> Result<ConnectionProfile> {
    let encrypted = connection.query_row(
        "SELECT payload_version, payload_nonce, payload_ciphertext FROM capture_connection_profiles WHERE profile_id = ?1",
        [profile_id], |row| Ok((row.get::<_, i64>(0)?, row.get::<_, Vec<u8>>(1)?, row.get::<_, Vec<u8>>(2)?)),
    ).optional().map_err(storage_error)?.ok_or(CaptureError::CaptureNotFound)?;
    let plaintext = decrypt_bytes(
        key,
        &profile_aad(profile_id),
        encrypted.0,
        &encrypted.1,
        &encrypted.2,
    )?;
    let profile: ConnectionProfile =
        serde_json::from_slice(&plaintext).map_err(|_| CaptureError::UnreadableCapture)?;
    if profile.profile_id != profile_id
        || profile.actor_user_id == 0
        || canonical_rest_root(&profile.rest_root)? != profile.rest_root
        || profile.username.is_empty()
        || profile.username.chars().any(char::is_control)
    {
        return Err(CaptureError::UnreadableCapture);
    }
    Ok(profile)
}

fn destination_from_row(row: &rusqlite::Row<'_>) -> rusqlite::Result<CaptureDestination> {
    let unsigned = |column| -> rusqlite::Result<Option<u64>> {
        row.get::<_, Option<String>>(column)?
            .map(|value| {
                let parsed = value
                    .parse::<u64>()
                    .map_err(|_| to_sql_error(CaptureError::UnreadableCapture))?;
                if parsed == 0 {
                    return Err(to_sql_error(CaptureError::UnreadableCapture));
                }
                Ok(parsed)
            })
            .transpose()
    };
    Ok(CaptureDestination {
        capture_id: row.get(0)?,
        profile_id: row.get(1)?,
        state: row.get(2)?,
        error_code: row.get(3)?,
        note_id: unsigned(4)?,
        note_version: unsigned(5)?,
        task_id: unsigned(6)?,
        request_digest: row.get(7)?,
        next_retry_at_ms: row.get(8)?,
    })
}

fn read_destination(connection: &Connection, capture_id: &str) -> Result<CaptureDestination> {
    connection
        .query_row(
            "SELECT capture_id, profile_id, state, error_code, note_id, note_version, task_id,
                request_digest, next_retry_at_ms
         FROM capture_destinations WHERE capture_id = ?1",
            [capture_id],
            destination_from_row,
        )
        .optional()
        .map_err(storage_error)?
        .ok_or(CaptureError::CaptureNotFound)
}

fn require_capture(connection: &Connection, capture_id: &str, device_id: &str) -> Result<()> {
    ordinary_draft_screenshot::require_unbound(connection, capture_id)?;
    let present: bool = connection.query_row(
        "SELECT EXISTS(SELECT 1 FROM captures WHERE capture_id = ?1 AND device_id = ?2 AND deleted_at_ms IS NULL)",
        params![capture_id, device_id], |row| row.get(0),
    ).map_err(storage_error)?;
    if present {
        Ok(())
    } else {
        Err(CaptureError::CaptureNotFound)
    }
}

fn request_digest(bytes: &[u8]) -> String {
    Sha256::digest(bytes)
        .iter()
        .map(|byte| format!("{byte:02x}"))
        .collect()
}

fn valid_digest(digest: &str) -> bool {
    digest.len() == 64
        && digest
            .bytes()
            .all(|byte| byte.is_ascii_digit() || (b'a'..=b'f').contains(&byte))
}

fn validate_manifest(capture_id: &str, bytes: &[u8]) -> Result<()> {
    if bytes.is_empty()
        || bytes.len() > 384 * 1024
        || (bytes.len() > MAX_MANIFEST_BYTES
            && !crate::pandatask_delivery::is_quoted_manifest(bytes))
    {
        return Err(CaptureError::CaptureTooLarge);
    }
    let json: serde_json::Value =
        serde_json::from_slice(bytes).map_err(|_| CaptureError::UnreadableCapture)?;
    if !json.is_object()
        || json.get("capture_id").and_then(serde_json::Value::as_str) != Some(capture_id)
        || json
            .get("protocol_version")
            .and_then(serde_json::Value::as_u64)
            != Some(1)
    {
        return Err(CaptureError::UnreadableCapture);
    }
    Ok(())
}

fn read_manifest(
    connection: &Connection,
    key: &EncryptionKey,
    destination: &CaptureDestination,
) -> Result<Option<Zeroizing<Vec<u8>>>> {
    if destination.request_digest.is_none() {
        return Ok(None);
    }
    let profile_id = destination
        .profile_id
        .as_deref()
        .ok_or(CaptureError::UnreadableCapture)?;
    let encrypted = connection.query_row(
        "SELECT manifest_version, manifest_nonce, manifest_ciphertext FROM capture_destinations WHERE capture_id = ?1",
        [&destination.capture_id], |row| Ok((row.get::<_, i64>(0)?, row.get::<_, Vec<u8>>(1)?, row.get::<_, Vec<u8>>(2)?)),
    ).map_err(storage_error)?;
    let plaintext = decrypt_bytes(
        key,
        &request_aad(&destination.capture_id, profile_id),
        encrypted.0,
        &encrypted.1,
        &encrypted.2,
    )?;
    validate_manifest(&destination.capture_id, &plaintext)?;
    if destination.request_digest.as_deref() != Some(request_digest(&plaintext).as_str()) {
        return Err(CaptureError::UnreadableCapture);
    }
    Ok(Some(plaintext))
}

fn is_record_corruption(error: &CaptureError) -> bool {
    matches!(
        error,
        CaptureError::UnreadableCapture
            | CaptureError::CaptureTooLarge
            | CaptureError::EmptyCapture
            | CaptureError::InvalidCaptureId
            | CaptureError::InvalidBrowserCapture
            | CaptureError::InvalidSourceObservation
            | CaptureError::InvalidCaptureTitle
            | CaptureError::InvalidClientName
            | CaptureError::TaskNameRequired
    )
}

fn quarantine(connection: &Connection, capture_id: &str, code: &str) -> Result<()> {
    connection
        .execute(
            "UPDATE capture_destinations SET state = 'needs_attention', error_code = ?1,
            next_retry_at_ms = NULL WHERE capture_id = ?2 AND state != 'accepted'",
            params![code, capture_id],
        )
        .map_err(storage_error)?;
    Ok(())
}

pub(super) fn inherit_annotation_destination(
    connection: &Connection,
    parent_id: &str,
    child_id: &str,
) -> Result<()> {
    let parent = read_destination(connection, parent_id)?;
    let child = read_destination(connection, child_id)?;
    if child.request_digest.is_some() || child.state == "accepted" || child.state == "uploading" {
        return Err(CaptureError::StorageUnavailable);
    }
    connection
        .execute(
            "UPDATE capture_destinations SET profile_id = ?1, state = ?2,
            error_code = NULL, next_retry_at_ms = NULL WHERE capture_id = ?3",
            params![
                parent.profile_id,
                if parent.profile_id.is_some() {
                    "queued"
                } else {
                    "protected_local"
                },
                child_id
            ],
        )
        .map_err(storage_error)?;
    Ok(())
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::{capture::AttachmentRole, key_store::TestKeyProvider};

    fn open(directory: &tempfile::TempDir) -> Spool<TestKeyProvider> {
        Spool::open(path(directory), TestKeyProvider::new([42; 32])).expect("open isolated spool")
    }

    fn path(directory: &tempfile::TempDir) -> PathBuf {
        directory.path().join("state").join("spool.sqlite3")
    }

    fn readonly_connection(path: &Path) -> Connection {
        Connection::open_with_flags(path, rusqlite::OpenFlags::SQLITE_OPEN_READ_ONLY)
            .expect("open read-only SQLite connection")
    }

    fn sqlite_durable_artifact_snapshot(path: &Path) -> (Vec<u8>, Option<Vec<u8>>) {
        let wal = match fs::read(PathBuf::from(format!("{}-wal", path.display()))) {
            Ok(bytes) if bytes.is_empty() => None,
            Ok(bytes) => Some(bytes),
            Err(error) if error.kind() == std::io::ErrorKind::NotFound => None,
            Err(error) => panic!("read WAL: {error}"),
        };
        (fs::read(path).expect("database bytes"), wal)
    }

    fn profile(spool: &mut Spool<TestKeyProvider>, actor: u64) -> ConnectionProfile {
        spool
            .save_connection_profile(
                "https://capture.example.test/site/wp-json/pandatask/v1",
                actor,
                "private-user",
            )
            .expect("save profile")
    }

    fn activate(spool: &mut Spool<TestKeyProvider>, actor: u64) -> ConnectionProfile {
        let profile = profile(spool, actor);
        spool
            .select_connection_profile(Some(&profile.profile_id))
            .expect("select profile");
        profile
    }

    fn manifest(capture_id: &str) -> Vec<u8> {
        serde_json::to_vec(&serde_json::json!({
            "protocol_version": 1,
            "capture_id": capture_id,
            "text": "private frozen request with /srv/synthetic/private-document.pdf"
        }))
        .expect("fixture manifest")
    }

    #[test]
    fn frozen_quote_bound_requires_valid_excerpt_and_preserves_legacy_cap() {
        let mut manifest: serde_json::Value =
            serde_json::from_str(include_str!("../../contracts/selection-v1.json")).unwrap();
        let capture_id = manifest["capture_id"].as_str().unwrap().to_owned();
        manifest["text"] = serde_json::json!("b".repeat(65536));
        manifest["observation"]["excerpt"] = serde_json::json!("q".repeat(65536));
        let bytes = serde_json::to_vec(&manifest).unwrap();
        assert!(bytes.len() > MAX_MANIFEST_BYTES);
        assert!(validate_manifest(&capture_id, &bytes).is_ok());
        manifest["observation"]["excerpt"] = serde_json::json!(42);
        let mut invalid = serde_json::to_vec(&manifest).unwrap();
        invalid.resize(MAX_MANIFEST_BYTES + 1, b' ');
        assert!(validate_manifest(&capture_id, &invalid).is_err());
        manifest["observation"]
            .as_object_mut()
            .unwrap()
            .remove("excerpt");
        let mut bytes = serde_json::to_vec(&manifest).unwrap();
        bytes.resize(MAX_MANIFEST_BYTES + 1, b' ');
        assert!(validate_manifest(&capture_id, &bytes).is_err());
        bytes.resize(384 * 1024 + 1, b' ');
        assert!(validate_manifest(&capture_id, &bytes).is_err());
    }

    #[test]
    fn version_twelve_spool_migrates_semantic_guard_to_fourteen_without_shape_change() {
        let directory = tempfile::tempdir().unwrap();
        let path = directory.path().join("spool.sqlite3");
        let provider = TestKeyProvider::new([83; 32]);
        {
            let spool = Spool::open(&path, provider.clone()).unwrap();
            spool
                .connection
                .execute(
                    "UPDATE spool_metadata SET value = '12' WHERE key = 'schema_version'",
                    [],
                )
                .unwrap();
        }
        let spool = Spool::open(&path, provider).unwrap();
        assert_eq!(super::read_schema_version(&spool.connection).unwrap(), "14");
    }

    fn screenshot_with_intent(spool: &mut Spool<TestKeyProvider>) -> CaptureReceipt {
        let bytes = b"synthetic original screenshot";
        let descriptor = AttachmentDescriptor {
            attachment_id: Uuid::now_v7().to_string(),
            role: AttachmentRole::Screenshot,
            media_type: "image/png".to_owned(),
            expected_size: bytes.len() as u64,
            sha256: request_digest(bytes),
            filename: None,
            dimensions: None,
            duration_ms: None,
        };
        match spool
            .save_attachment_capture_with_annotation_intent(
                CaptureEnvelopeKind::Screenshot,
                None,
                AttachmentInput {
                    descriptor,
                    reader: Cursor::new(bytes),
                },
                Uuid::now_v7().to_string(),
                AnnotationIntentMode::Write,
            )
            .expect("screenshot with intent")
        {
            AttachmentCaptureSaveOutcome::Committed(receipt)
            | AttachmentCaptureSaveOutcome::RepairPending(receipt) => receipt,
        }
    }

    #[test]
    fn profile_rotation_identity_limits_and_root_validation_are_local() {
        let directory = tempfile::tempdir().expect("temporary directory");
        let mut spool = open(&directory);
        let first = profile(&mut spool, 1);
        assert!(
            spool
                .active_connection_profile()
                .expect("no implicit selection")
                .is_none()
        );
        let rotated = spool
            .save_connection_profile(
                "https://CAPTURE.example.test:443/site/wp-json/pandatask/v1/",
                1,
                "rotated-user",
            )
            .expect("same verified identity");
        assert_eq!(rotated.profile_id, first.profile_id);
        assert_eq!(rotated.username, "rotated-user");
        assert!(rotated.rest_root.ends_with("/wp-json/pandatask/v1/"));
        let other_site = spool
            .save_connection_profile(
                "https://other.example.test/wp-json/pandatask/v1/",
                1,
                "user",
            )
            .expect("different site");
        assert_ne!(other_site.profile_id, first.profile_id);
        for invalid in [
            "http://example.test/wp-json/pandatask/v1/",
            "http://localhost:8123/wp-json/pandatask/v1/",
            "http://127.0.0.1/wp-json/pandatask/v1/",
            "https://user:password@example.test/wp-json/pandatask/v1/",
            "https://@example.test/wp-json/pandatask/v1/",
            "https://example.test/wp-json/pandatask/v1/?query=1",
            "https://example.test/wp-json/pandatask/v1/#fragment",
            "https://example.test/wp-json/pandatask/v1/\n",
        ] {
            assert!(spool.save_connection_profile(invalid, 2, "user").is_err());
        }
        spool
            .save_connection_profile("http://127.0.0.1:8123/wp-json/pandatask/v1/", 1, "fixture")
            .expect("numeric explicit-port loopback test support");
        for actor in 2..=14 {
            profile(&mut spool, actor);
        }
        assert_eq!(spool.connection_profiles().expect("profiles").len(), 16);
        assert!(
            spool
                .save_connection_profile(&first.rest_root, 15, "overflow")
                .is_err()
        );
        let same = spool
            .save_connection_profile(&first.rest_root, 1, "new credential username")
            .expect("rotation allowed at capacity");
        assert_eq!(same.profile_id, first.profile_id);
    }

    #[test]
    fn active_account_and_site_switches_never_retarget_existing_captures() {
        let directory = tempfile::tempdir().expect("temporary directory");
        let mut spool = open(&directory);
        let a = activate(&mut spool, 1);
        let capture_a = spool
            .save_text_capture("account one capture")
            .expect("capture A");
        let b = activate(&mut spool, 2);
        let capture_b = spool
            .save_text_capture("account two capture")
            .expect("capture B");
        spool
            .select_connection_profile(None)
            .expect("disconnect selection");
        let local = spool
            .save_text_capture("unassigned capture")
            .expect("local capture");
        let local_destination =
            read_destination(&spool.connection, &local.capture_id).expect("local destination");
        assert_eq!(local_destination.state, "protected_local");
        assert!(local_destination.profile_id.is_none());
        spool
            .select_connection_profile(Some(&b.profile_id))
            .expect("switch back");
        assert!(
            spool
                .assign_capture_destination(&capture_a.capture_id, &b.profile_id)
                .is_err()
        );
        spool
            .assign_capture_destination(&local.capture_id, &a.profile_id)
            .expect("explicit assignment");
        for capture in [&capture_a, &local] {
            assert_eq!(
                read_destination(&spool.connection, &capture.capture_id)
                    .expect("binding")
                    .profile_id,
                Some(a.profile_id.clone())
            );
        }
        assert_eq!(
            read_destination(&spool.connection, &capture_b.capture_id)
                .expect("binding B")
                .profile_id,
            Some(b.profile_id)
        );
        assert_eq!(
            spool
                .capture_destinations(10)
                .expect("receipt projection")
                .len(),
            3
        );
    }

    #[test]
    fn annotation_inherits_parent_and_explicit_assignment_expands_only_compatible_group() {
        let directory = tempfile::tempdir().expect("temporary directory");
        let mut spool = open(&directory);
        let a = activate(&mut spool, 1);
        let parent_a = screenshot_with_intent(&mut spool);
        let b = activate(&mut spool, 2);
        let child_a = spool
            .save_annotation_text(&parent_a.capture_id, "annotation follows parent")
            .expect("save annotation while another account active");
        assert_eq!(
            read_destination(&spool.connection, &child_a.capture_id)
                .expect("child binding")
                .profile_id,
            Some(a.profile_id.clone())
        );
        assert!(
            spool
                .assign_capture_destination(&child_a.capture_id, &b.profile_id)
                .is_err()
        );
        spool
            .select_connection_profile(None)
            .expect("local-only capture");
        let local_parent = screenshot_with_intent(&mut spool);
        let local_child = spool
            .save_annotation_text(&local_parent.capture_id, "local annotation")
            .expect("local annotation");
        spool
            .assign_capture_destination(&local_child.capture_id, &a.profile_id)
            .expect("assign screenshot group");
        for id in [&local_child.capture_id, &local_parent.capture_id] {
            assert_eq!(
                read_destination(&spool.connection, id)
                    .expect("group binding")
                    .profile_id,
                Some(a.profile_id.clone())
            );
        }
        // A contradictory preexisting binding cannot be repaired by retargeting.
        spool
            .connection
            .execute(
                "UPDATE capture_destinations SET profile_id = ?1 WHERE capture_id = ?2",
                params![b.profile_id, local_child.capture_id],
            )
            .expect("cross-bound fixture");
        let before = read_destination(&spool.connection, &local_parent.capture_id)
            .expect("before refused group assignment");
        assert!(
            spool
                .assign_capture_destination(&local_parent.capture_id, &a.profile_id)
                .is_err()
        );
        assert_eq!(
            read_destination(&spool.connection, &local_parent.capture_id)
                .expect("unchanged parent"),
            before
        );
    }

    #[test]
    fn exact_frozen_request_and_verified_receipt_survive_restart_without_cleanup() {
        let directory = tempfile::tempdir().expect("temporary directory");
        let mut spool = open(&directory);
        let a = activate(&mut spool, 1);
        let capture = screenshot_with_intent(&mut spool);
        let bytes = manifest(&capture.capture_id);
        let digest = request_digest(&bytes);
        assert!(
            spool
                .complete_capture_delivery(&capture.capture_id, &a.profile_id, &digest, 31, 2)
                .is_err()
        );
        assert_eq!(
            spool
                .freeze_capture_request(&capture.capture_id, &a.profile_id, &bytes)
                .expect("freeze exact bytes"),
            digest
        );
        assert_eq!(
            spool
                .freeze_capture_request(&capture.capture_id, &a.profile_id, &bytes)
                .expect("identical freeze replay"),
            digest
        );
        let mut changed = bytes.clone();
        changed.push(b' ');
        assert!(
            spool
                .freeze_capture_request(&capture.capture_id, &a.profile_id, &changed)
                .is_err()
        );
        assert!(
            spool
                .freeze_capture_request(
                    &capture.capture_id,
                    &a.profile_id,
                    b"{\"protocol_version\":2}"
                )
                .is_err()
        );
        let lease = spool
            .claim_capture_delivery()
            .expect("claim")
            .expect("leased capture");
        assert_eq!(lease.manifest.expect("frozen bytes").as_slice(), bytes);
        let b = activate(&mut spool, 2);
        assert!(
            spool
                .complete_capture_delivery(&capture.capture_id, &b.profile_id, &digest, 31, 2)
                .is_err()
        );
        assert!(
            spool
                .complete_capture_delivery(
                    &capture.capture_id,
                    &a.profile_id,
                    &"0".repeat(64),
                    31,
                    2
                )
                .is_err()
        );
        assert!(
            spool
                .complete_capture_delivery(&capture.capture_id, &a.profile_id, &digest, 0, 2)
                .is_err()
        );
        assert_eq!(
            spool
                .get_capture(&capture.capture_id)
                .expect("original receipt")
                .receipt
                .delivery_state,
            DeliveryState::Pending
        );
        let attachments_before = fs::read_dir(spool.attachment_root.join("blobs"))
            .expect("blobs")
            .count();
        drop(spool);
        let mut reopened = open(&directory);
        let replay = reopened
            .claim_capture_delivery()
            .expect("restart returns interrupted lease")
            .expect("replayed capture");
        assert_eq!(replay.profile.profile_id, a.profile_id);
        assert_eq!(
            replay.manifest.expect("unchanged exact bytes").as_slice(),
            bytes
        );
        reopened
            .complete_capture_delivery(&capture.capture_id, &a.profile_id, &digest, 31, 2)
            .expect("verified receipt");
        reopened
            .complete_capture_delivery(&capture.capture_id, &a.profile_id, &digest, 31, 2)
            .expect("lost-response receipt replay");
        assert!(
            reopened
                .complete_capture_delivery(&capture.capture_id, &a.profile_id, &digest, 31, 3)
                .is_err()
        );
        assert_eq!(
            reopened
                .get_capture(&capture.capture_id)
                .expect("accepted receipt")
                .receipt
                .delivery_state,
            DeliveryState::Sent
        );
        assert_eq!(
            fs::read_dir(reopened.attachment_root.join("blobs"))
                .expect("retained blobs")
                .count(),
            attachments_before
        );
        for suffix in ["", "-wal"] {
            let candidate = PathBuf::from(format!("{}{}", path(&directory).display(), suffix));
            if let Ok(sqlite) = fs::read(candidate) {
                for private in [
                    "capture.example.test",
                    "private-user",
                    "private frozen request",
                    "/srv/synthetic/private-document.pdf",
                ] {
                    assert!(
                        !sqlite
                            .windows(private.len())
                            .any(|window| window == private.as_bytes()),
                        "plaintext persisted"
                    );
                }
            }
        }
    }

    #[test]
    fn unreadable_capture_or_manifest_is_quarantined_without_blocking_following_record() {
        let directory = tempfile::tempdir().expect("temporary directory");
        let mut spool = open(&directory);
        let a = activate(&mut spool, 1);
        let corrupt = spool
            .save_text_capture("corrupt capture fixture")
            .expect("capture");
        let frozen = spool
            .save_text_capture("corrupt manifest fixture")
            .expect("frozen capture");
        let valid = spool
            .save_text_capture("valid following fixture")
            .expect("valid capture");
        spool
            .freeze_capture_request(
                &frozen.capture_id,
                &a.profile_id,
                &manifest(&frozen.capture_id),
            )
            .expect("freeze");
        spool.connection.execute("UPDATE captures SET payload_ciphertext = zeroblob(32), created_at_ms = 1 WHERE capture_id = ?1", [&corrupt.capture_id]).expect("tamper capture");
        spool
            .connection
            .execute(
                "UPDATE captures SET created_at_ms = 2 WHERE capture_id = ?1",
                [&frozen.capture_id],
            )
            .expect("stable ordering");
        spool.connection.execute("UPDATE capture_destinations SET manifest_ciphertext = zeroblob(32) WHERE capture_id = ?1", [&frozen.capture_id]).expect("tamper manifest");
        let next = spool
            .claim_capture_delivery()
            .expect("bounded skip")
            .expect("following valid record");
        assert_eq!(next.destination.capture_id, valid.capture_id);
        for id in [&corrupt.capture_id, &frozen.capture_id] {
            let destination = read_destination(&spool.connection, id).expect("quarantine");
            assert_eq!(destination.state, "needs_attention");
            assert_eq!(
                destination.error_code.as_deref(),
                Some(LOCAL_CAPTURE_UNREADABLE_ERROR)
            );
        }
        spool.retry_capture_delivery().expect("safe retry button");
        assert!(
            spool
                .claim_capture_delivery()
                .expect("quarantine excluded")
                .is_none()
        );
        drop(spool);
        let reopened = open(&directory);
        for id in [&corrupt.capture_id, &frozen.capture_id] {
            assert_eq!(
                read_destination(&reopened.connection, id)
                    .expect("durable quarantine")
                    .state,
                "needs_attention"
            );
        }
        let ciphertext: Vec<u8> = reopened
            .connection
            .query_row(
                "SELECT payload_ciphertext FROM captures WHERE capture_id = ?1",
                [&corrupt.capture_id],
                |row| row.get(0),
            )
            .expect("retained corrupt bytes");
        assert_eq!(ciphertext, vec![0; 32]);
    }

    #[test]
    fn unreadable_profile_authority_fails_closed_without_quarantining_captures() {
        let directory = tempfile::tempdir().expect("temporary directory");
        let mut spool = open(&directory);
        let a = activate(&mut spool, 1);
        let capture = spool
            .save_text_capture("capture with unreadable profile")
            .expect("capture");
        spool.connection.execute(
            "UPDATE capture_connection_profiles SET payload_ciphertext = zeroblob(32) WHERE profile_id = ?1",
            [&a.profile_id],
        ).expect("tamper account authority fixture");
        assert!(matches!(
            spool.claim_capture_delivery(),
            Err(CaptureError::UnreadableCapture)
        ));
        let destination = read_destination(&spool.connection, &capture.capture_id)
            .expect("unchanged destination");
        assert_eq!(destination.state, "queued");
        assert!(destination.error_code.is_none());
    }

    #[test]
    fn parent_pending_is_bounded_and_retry_uses_exact_allowlist() {
        let directory = tempfile::tempdir().expect("temporary directory");
        let mut spool = open(&directory);
        let a = activate(&mut spool, 1);
        let parent = screenshot_with_intent(&mut spool);
        let child = spool
            .save_annotation_text(&parent.capture_id, "child pending parent")
            .expect("child");
        spool
            .connection
            .execute(
                "UPDATE captures SET created_at_ms = 1 WHERE capture_id = ?1",
                [&child.capture_id],
            )
            .expect("child oldest");
        let claim = spool
            .claim_capture_delivery()
            .expect("skip child")
            .expect("parent claimed");
        assert_eq!(claim.destination.capture_id, parent.capture_id);
        assert!(
            spool
                .claim_capture_delivery()
                .expect("no busy loop on child")
                .is_none()
        );
        let digest = spool
            .freeze_capture_request(
                &parent.capture_id,
                &a.profile_id,
                &manifest(&parent.capture_id),
            )
            .expect("freeze parent");
        spool
            .complete_capture_delivery(&parent.capture_id, &a.profile_id, &digest, 11, 5)
            .expect("parent accepted");
        spool
            .retry_capture_delivery()
            .expect("parent pending safe retry");
        let claim = spool
            .claim_capture_delivery()
            .expect("child eligible")
            .expect("child claim");
        assert_eq!(
            claim.parent_capture_id.as_deref(),
            Some(parent.capture_id.as_str())
        );
        assert_eq!(claim.parent_receipt, Some((11, 5)));
        for code in [
            "local_capture_unreadable",
            "manifest_conflict",
            "permanent_oversize",
            "unrecognized_code",
        ] {
            spool
                .defer_capture_delivery(&child.capture_id, code, None)
                .expect("attention");
            spool.retry_capture_delivery().expect("retry safe subset");
            assert_eq!(
                read_destination(&spool.connection, &child.capture_id)
                    .expect("not retried")
                    .state,
                "needs_attention"
            );
        }
        for code in RETRYABLE_ERRORS {
            spool
                .defer_capture_delivery(&child.capture_id, code, None)
                .expect("transient attention");
            spool.retry_capture_delivery().expect("safe retry");
            assert_eq!(
                read_destination(&spool.connection, &child.capture_id)
                    .expect("retried")
                    .state,
                "queued"
            );
        }
        assert!(
            spool
                .defer_capture_delivery(&child.capture_id, "private path /srv/user", None)
                .is_err()
        );
    }

    #[test]
    fn recovery_imports_stay_unassigned_and_reimport_preserves_existing_binding() {
        let directory = tempfile::tempdir().expect("temporary directory");
        let archive = directory.path().join("synthetic-recovery.ccra");
        let parent_archive = directory.path().join("parent-only-recovery.ccra");
        let mut source = open(&directory);
        let a = activate(&mut source, 1);
        let parent = screenshot_with_intent(&mut source);
        source
            .export_recovery_archive(&parent_archive, "synthetic fixture password")
            .expect("parent-only archive");
        let target_directory = tempfile::tempdir().expect("target directory");
        let mut target = open(&target_directory);
        let target_profile = activate(&mut target, 2);
        target
            .import_recovery_archive(&parent_archive, "synthetic fixture password")
            .expect("initial parent import");
        assert!(
            read_destination(&target.connection, &parent.capture_id)
                .expect("new imported parent unassigned")
                .profile_id
                .is_none()
        );
        target
            .assign_capture_destination(&parent.capture_id, &target_profile.profile_id)
            .expect("bind existing parent before importing child");
        let child = source
            .save_annotation_text(&parent.capture_id, "imported child")
            .expect("child");
        source
            .export_recovery_archive(&archive, "synthetic fixture password")
            .expect("archive");
        target
            .import_recovery_archive(&archive, "synthetic fixture password")
            .expect("import");
        let imported_child = read_destination(&target.connection, &child.capture_id)
            .expect("imported child destination");
        assert!(imported_child.profile_id.is_none());
        assert_eq!(imported_child.state, "protected_local");
        assert_eq!(
            read_destination(&target.connection, &parent.capture_id)
                .expect("existing parent retains binding")
                .profile_id,
            Some(target_profile.profile_id.clone())
        );
        target
            .assign_capture_destination(&child.capture_id, &target_profile.profile_id)
            .expect("assign imported group");
        target
            .import_recovery_archive(&archive, "synthetic fixture password")
            .expect("idempotent reimport");
        assert_eq!(
            read_destination(&target.connection, &child.capture_id)
                .expect("binding retained")
                .profile_id,
            Some(target_profile.profile_id)
        );
        assert_eq!(
            read_destination(&source.connection, &parent.capture_id)
                .expect("source binding retained")
                .profile_id,
            Some(a.profile_id)
        );
    }

    #[test]
    fn every_legacy_schema_migrates_to_unassigned_without_reencrypting_captures() {
        let migrations = [
            MIGRATION_V1,
            MIGRATION_V2,
            MIGRATION_V3,
            MIGRATION_V4,
            MIGRATION_V5,
            MIGRATION_V6,
            MIGRATION_V7,
            MIGRATION_V8,
            MIGRATION_V9,
            MIGRATION_V10,
            MIGRATION_V11,
        ];
        for version in 1..=12 {
            let directory = tempfile::tempdir().expect("temporary directory");
            let spool_path = path(&directory);
            fs::create_dir_all(spool_path.parent().expect("parent")).expect("fixture directory");
            let connection = Connection::open(&spool_path).expect("legacy fixture");
            let applied = if version == 12 {
                &migrations[..]
            } else {
                &migrations[..version]
            };
            for migration in applied {
                connection
                    .execute_batch(migration)
                    .expect("legacy migration");
            }
            connection
                .execute(
                    "INSERT INTO spool_metadata (key,value) VALUES ('schema_version',?1)",
                    [version.to_string()],
                )
                .expect("legacy marker");
            let key = EncryptionKey::from_bytes(&[42; 32]).expect("fixture key");
            let capture_id = Uuid::now_v7().to_string();
            let encrypted = encrypt_bytes(&key, &capture_id, b"unchanged legacy ciphertext")
                .expect("legacy encryption");
            connection.execute(
                "INSERT INTO captures (capture_id,device_id,idempotency_key,created_at_ms,updated_at_ms,
                    payload_version,payload_nonce,payload_ciphertext,delivery_state)
                 VALUES (?1,'fixture-device',?1,1,1,?2,?3,?4,'pending')",
                params![capture_id, encrypted.version, encrypted.nonce, encrypted.ciphertext],
            ).expect("legacy capture");
            if version >= 2 {
                let canary = encrypt_spool_key_canary(&key).expect("fixture canary");
                connection
                    .execute(
                        "INSERT INTO spool_key_canary VALUES (1,?1,?2,?3)",
                        params![canary.version, canary.nonce, canary.ciphertext],
                    )
                    .expect("legacy canary");
            }
            drop(connection);
            let spool = open(&directory);
            assert_eq!(
                read_schema_version(&spool.connection).expect("new version"),
                SCHEMA_VERSION
            );
            let unchanged: (i64,Vec<u8>,Vec<u8>) = spool.connection.query_row(
                "SELECT payload_version,payload_nonce,payload_ciphertext FROM captures WHERE capture_id=?1",
                [&capture_id], |row| Ok((row.get(0)?,row.get(1)?,row.get(2)?)),
            ).expect("original ciphertext");
            assert_eq!(
                unchanged,
                (encrypted.version, encrypted.nonce, encrypted.ciphertext)
            );
            let destination =
                read_destination(&spool.connection, &capture_id).expect("unassigned legacy");
            assert_eq!(destination.state, "protected_local");
            assert!(destination.profile_id.is_none());
            assert!(destination.task_id.is_none());
            assert!(
                table_has_column(&spool.connection, "capture_destinations", "task_id").unwrap()
            );
            for schema_object in [
                "capture_destinations_due",
                "captures_assign_active_destination",
            ] {
                let exists: bool = spool
                    .connection
                    .query_row(
                        "SELECT EXISTS(SELECT 1 FROM sqlite_master WHERE name = ?1)",
                        [schema_object],
                        |row| row.get(0),
                    )
                    .unwrap();
                assert!(exists, "missing migrated schema object {schema_object}");
            }
        }
    }

    const LEGACY_DESTINATIONS_TABLE: &str = "
        CREATE TABLE capture_destinations_v12 (
            capture_id TEXT PRIMARY KEY NOT NULL REFERENCES captures(capture_id),
            profile_id TEXT REFERENCES capture_connection_profiles(profile_id),
            state TEXT NOT NULL CHECK (state IN (
                'protected_local', 'queued', 'uploading', 'accepted', 'needs_attention'
            )),
            error_code TEXT,
            note_id TEXT,
            note_version TEXT,
            request_digest TEXT,
            manifest_version INTEGER,
            manifest_nonce BLOB,
            manifest_ciphertext BLOB,
            next_retry_at_ms INTEGER,
            CHECK ((profile_id IS NULL AND state = 'protected_local')
                   OR (profile_id IS NOT NULL AND state != 'protected_local')),
            CHECK ((request_digest IS NULL AND manifest_version IS NULL
                    AND manifest_nonce IS NULL AND manifest_ciphertext IS NULL)
                   OR (length(request_digest) = 64 AND manifest_version = 1
                       AND manifest_nonce IS NOT NULL AND manifest_ciphertext IS NOT NULL)),
            CHECK ((note_id IS NULL AND note_version IS NULL AND state != 'accepted')
                   OR (note_id IS NOT NULL AND note_version IS NOT NULL AND state = 'accepted'
                       AND request_digest IS NOT NULL))
        );
        INSERT INTO capture_destinations_v12 (
            capture_id, profile_id, state, error_code, note_id, note_version,
            request_digest, manifest_version, manifest_nonce, manifest_ciphertext,
            next_retry_at_ms
        )
        SELECT capture_id, profile_id, state, error_code, note_id, note_version,
               request_digest, manifest_version, manifest_nonce, manifest_ciphertext,
               next_retry_at_ms
        FROM capture_destinations;
        DROP TRIGGER IF EXISTS captures_assign_active_destination;
        DROP TABLE capture_destinations;
        ALTER TABLE capture_destinations_v12 RENAME TO capture_destinations;
        CREATE INDEX IF NOT EXISTS capture_destinations_due
            ON capture_destinations(state, next_retry_at_ms);
        CREATE TRIGGER captures_assign_active_destination
        AFTER INSERT ON captures
        BEGIN
            INSERT INTO capture_destinations (capture_id, profile_id, state)
            SELECT NEW.capture_id, active.profile_id,
                   CASE WHEN active.profile_id IS NULL THEN 'protected_local' ELSE 'queued' END
            FROM (SELECT (SELECT profile_id FROM capture_active_profile WHERE singleton = 1) AS profile_id) AS active;
        END;
        UPDATE spool_metadata SET value = '12' WHERE key = 'schema_version';
    ";

    fn rows_for_migration_test(
        spool: &mut Spool<TestKeyProvider>,
    ) -> (String, String, String, String) {
        let local = spool
            .save_text_capture("Synthetic local migration row")
            .unwrap()
            .capture_id;
        let profile = spool
            .save_connection_profile(
                "https://example.invalid/wp-json/pandatask/v1/",
                7,
                "synthetic-user",
            )
            .unwrap();
        spool
            .select_connection_profile(Some(&profile.profile_id))
            .unwrap();
        let queued = spool
            .save_text_capture("Synthetic queued migration row")
            .unwrap()
            .capture_id;
        let manifest = serde_json::to_vec(&serde_json::json!({
            "protocol_version": 1,
            "capture_id": queued,
            "text": "Synthetic frozen manifest",
        }))
        .unwrap();
        spool
            .freeze_capture_request(&queued, &profile.profile_id, &manifest)
            .unwrap();
        let attention = spool
            .save_text_capture("Synthetic attention migration row")
            .unwrap()
            .capture_id;
        spool
            .defer_capture_delivery(&attention, "network_unavailable", None)
            .unwrap();
        let accepted = spool
            .save_text_capture("Synthetic accepted migration row")
            .unwrap()
            .capture_id;
        let manifest = serde_json::to_vec(&serde_json::json!({
            "protocol_version": 1,
            "capture_id": accepted,
            "text": "Synthetic accepted manifest",
        }))
        .unwrap();
        let digest = spool
            .freeze_capture_request(&accepted, &profile.profile_id, &manifest)
            .unwrap();
        spool
            .complete_capture_delivery(&accepted, &profile.profile_id, &digest, 41, 3)
            .unwrap();
        (local, queued, attention, accepted)
    }

    #[derive(Debug, PartialEq)]
    struct DestinationColumns {
        capture_id: String,
        profile_id: Option<String>,
        state: String,
        error_code: Option<String>,
        note_id: Option<String>,
        note_version: Option<String>,
        request_digest: Option<String>,
        manifest_version: Option<i64>,
        manifest_nonce: Option<Vec<u8>>,
        manifest_ciphertext: Option<Vec<u8>>,
        next_retry_at_ms: Option<i64>,
    }

    fn destination_columns(connection: &Connection) -> Vec<DestinationColumns> {
        let mut statement = connection
            .prepare(
                "SELECT capture_id, profile_id, state, error_code, note_id, note_version,
                        request_digest, manifest_version, manifest_nonce, manifest_ciphertext,
                        next_retry_at_ms
                 FROM capture_destinations ORDER BY capture_id",
            )
            .unwrap();
        let rows = statement
            .query_map([], |row| {
                Ok(DestinationColumns {
                    capture_id: row.get(0)?,
                    profile_id: row.get(1)?,
                    state: row.get(2)?,
                    error_code: row.get(3)?,
                    note_id: row.get(4)?,
                    note_version: row.get(5)?,
                    request_digest: row.get(6)?,
                    manifest_version: row.get(7)?,
                    manifest_nonce: row.get(8)?,
                    manifest_ciphertext: row.get(9)?,
                    next_retry_at_ms: row.get(10)?,
                })
            })
            .unwrap();
        rows.collect::<std::result::Result<Vec<_>, _>>().unwrap()
    }

    #[test]
    fn schema_twelve_migration_preserves_every_row_state_manifest_and_schema_objects() {
        let directory = tempfile::tempdir().unwrap();
        let path = path(&directory);
        let provider = TestKeyProvider::new([84; 32]);
        let (local, queued, attention, accepted) = {
            let mut spool = Spool::open(&path, provider.clone()).unwrap();
            let ids = rows_for_migration_test(&mut spool);
            spool
                .connection
                .execute_batch(LEGACY_DESTINATIONS_TABLE)
                .unwrap();
            ids
        };
        let connection = Connection::open(&path).unwrap();
        let before = destination_columns(&connection);
        assert_eq!(before.len(), 4);
        assert!(
            before
                .iter()
                .any(|row| row.capture_id == local && row.state == "protected_local")
        );
        assert!(before.iter().any(|row| row.capture_id == queued
            && row.state == "queued"
            && row.request_digest.is_some()
            && row.manifest_ciphertext.is_some()));
        assert!(before.iter().any(|row| row.capture_id == attention
            && row.state == "needs_attention"
            && row.error_code.as_deref() == Some("network_unavailable")));
        assert!(before.iter().any(|row| row.capture_id == accepted
            && row.state == "accepted"
            && row.note_id.as_deref() == Some("41")
            && row.note_version.as_deref() == Some("3")));
        drop(connection);
        let mut spool = Spool::open(&path, provider).unwrap();
        assert_eq!(read_schema_version(&spool.connection).unwrap(), "14");
        assert_eq!(destination_columns(&spool.connection), before);
        for row in read_all_destinations(&spool.connection) {
            assert!(row.task_id.is_none());
        }
        let new_capture = spool
            .save_text_capture("Synthetic capture after migration")
            .unwrap()
            .capture_id;
        assert_eq!(
            read_destination(&spool.connection, &new_capture)
                .unwrap()
                .state,
            "queued",
            "the destination trigger still assigns new captures"
        );
    }

    #[test]
    fn schema_thirteen_upgrade_preserves_captures_and_marks_fourteen() {
        let directory = tempfile::tempdir().unwrap();
        let path = path(&directory);
        let provider = TestKeyProvider::new([87; 32]);
        let (capture_id, before) = {
            let mut spool = Spool::open(&path, provider.clone()).unwrap();
            let capture_id = spool
                .save_text_capture("Synthetic schema thirteen capture")
                .unwrap()
                .capture_id;
            spool
                .connection
                .execute(
                    "UPDATE spool_metadata SET value = '13' WHERE key = 'schema_version'",
                    [],
                )
                .unwrap();
            let before: (i64, Vec<u8>, Vec<u8>) = spool
                .connection
                .query_row(
                    "SELECT payload_version, payload_nonce, payload_ciphertext
                     FROM captures WHERE capture_id = ?1",
                    [&capture_id],
                    |row| Ok((row.get(0)?, row.get(1)?, row.get(2)?)),
                )
                .unwrap();
            (capture_id, before)
        };
        let spool = Spool::open(&path, provider).unwrap();
        assert_eq!(read_schema_version(&spool.connection).unwrap(), "14");
        let after: (i64, Vec<u8>, Vec<u8>) = spool
            .connection
            .query_row(
                "SELECT payload_version, payload_nonce, payload_ciphertext
                 FROM captures WHERE capture_id = ?1",
                [&capture_id],
                |row| Ok((row.get(0)?, row.get(1)?, row.get(2)?)),
            )
            .unwrap();
        assert_eq!(after, before);
        assert_eq!(
            spool
                .get_capture(&capture_id)
                .expect("capture survives")
                .text,
            "Synthetic schema thirteen capture"
        );
        assert!(
            table_has_column(&spool.connection, "capture_destinations", "task_id").unwrap(),
            "schema fourteen keeps the schema thirteen table shape"
        );
    }

    fn read_all_destinations(connection: &Connection) -> Vec<CaptureDestination> {
        let mut statement = connection
            .prepare(
                "SELECT capture_id, profile_id, state, error_code, note_id, note_version,
                        task_id, request_digest, next_retry_at_ms
                 FROM capture_destinations ORDER BY capture_id",
            )
            .unwrap();
        statement
            .query_map([], destination_from_row)
            .unwrap()
            .collect::<std::result::Result<Vec<_>, _>>()
            .unwrap()
    }

    #[test]
    fn interrupted_schema_twelve_migration_fails_closed_without_data_loss() {
        let directory = tempfile::tempdir().unwrap();
        let path = path(&directory);
        let provider = TestKeyProvider::new([85; 32]);
        let id = {
            let mut spool = Spool::open(&path, provider.clone()).unwrap();
            let id = spool
                .save_text_capture("Synthetic interrupted migration row")
                .unwrap()
                .capture_id;
            spool
                .connection
                .execute_batch(LEGACY_DESTINATIONS_TABLE)
                .unwrap();
            id
        };
        let connection = Connection::open(&path).unwrap();
        let before = destination_columns(&connection);
        let partial = MIGRATION_V12
            .split("DROP TABLE capture_destinations;")
            .next()
            .unwrap();
        connection.execute_batch(partial).unwrap();
        let scratch_exists: bool = connection
            .query_row(
                "SELECT EXISTS(SELECT 1 FROM sqlite_master WHERE name = 'capture_destinations_v13')",
                [],
                |row| row.get(0),
            )
            .unwrap();
        assert!(scratch_exists);
        drop(connection);
        assert!(matches!(
            Spool::open(&path, provider.clone()),
            Err(CaptureError::StorageUnavailable)
        ));
        let connection = Connection::open(&path).unwrap();
        assert_eq!(read_schema_version(&connection).unwrap(), "12");
        assert_eq!(destination_columns(&connection), before);
        assert!(
            !table_has_column(&connection, "capture_destinations", "task_id").unwrap(),
            "the interrupted migration must leave the legacy table shape intact"
        );
        connection
            .execute_batch("DROP TABLE capture_destinations_v13;")
            .unwrap();
        drop(connection);
        let spool = Spool::open(&path, provider).unwrap();
        assert_eq!(read_schema_version(&spool.connection).unwrap(), "14");
        assert_eq!(destination_columns(&spool.connection), before);
        assert_eq!(
            read_destination(&spool.connection, &id).unwrap().state,
            "protected_local"
        );
    }

    #[test]
    fn previous_schema_check_refuses_schema_fourteen_without_writing() {
        let directory = tempfile::tempdir().unwrap();
        let path = path(&directory);
        let provider = TestKeyProvider::new([86; 32]);
        {
            let mut spool = Spool::open(&path, provider.clone()).unwrap();
            spool
                .save_text_capture("Synthetic schema fourteen row")
                .unwrap();
        }
        let before = sqlite_durable_artifact_snapshot(&path);
        let connection = readonly_connection(&path);
        assert_eq!(read_schema_version(&connection).unwrap(), "14");
        // This is the complete whitelist the previous build accepted.
        let previous_build_reads = |version: &str| {
            matches!(
                version,
                "1" | "2" | "3" | "4" | "5" | "6" | "7" | "8" | "9" | "10" | "11" | "12" | "13"
            )
        };
        assert!(previous_build_reads("13"));
        assert!(!previous_build_reads(
            &read_schema_version(&connection).unwrap()
        ));
        drop(connection);
        assert_eq!(sqlite_durable_artifact_snapshot(&path), before);
    }
}
