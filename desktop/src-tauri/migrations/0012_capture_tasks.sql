-- Accepted task deliveries carry a task identifier and may have no Note at
-- all. Rebuild the destination table with the same rows, index and trigger so
-- the accepted-row CHECK can describe either outcome.
CREATE TABLE capture_destinations_v13 (
    capture_id TEXT PRIMARY KEY NOT NULL REFERENCES captures(capture_id),
    profile_id TEXT REFERENCES capture_connection_profiles(profile_id),
    state TEXT NOT NULL CHECK (state IN (
        'protected_local', 'queued', 'uploading', 'accepted', 'needs_attention'
    )),
    error_code TEXT,
    note_id TEXT,
    note_version TEXT,
    task_id TEXT,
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
    CHECK ((note_id IS NULL) = (note_version IS NULL)),
    CHECK ((state != 'accepted'
            AND note_id IS NULL AND note_version IS NULL AND task_id IS NULL)
           OR (state = 'accepted' AND request_digest IS NOT NULL
               AND (note_id IS NOT NULL OR task_id IS NOT NULL)))
);

INSERT INTO capture_destinations_v13 (
    capture_id, profile_id, state, error_code, note_id, note_version,
    task_id, request_digest, manifest_version, manifest_nonce,
    manifest_ciphertext, next_retry_at_ms
)
SELECT capture_id, profile_id, state, error_code, note_id, note_version,
       NULL, request_digest, manifest_version, manifest_nonce,
       manifest_ciphertext, next_retry_at_ms
FROM capture_destinations;

DROP TRIGGER IF EXISTS captures_assign_active_destination;
DROP TABLE capture_destinations;
ALTER TABLE capture_destinations_v13 RENAME TO capture_destinations;

CREATE INDEX IF NOT EXISTS capture_destinations_due
    ON capture_destinations(state, next_retry_at_ms);

CREATE TRIGGER IF NOT EXISTS captures_assign_active_destination
AFTER INSERT ON captures
BEGIN
    INSERT INTO capture_destinations (capture_id, profile_id, state)
    SELECT NEW.capture_id, active.profile_id,
           CASE WHEN active.profile_id IS NULL THEN 'protected_local' ELSE 'queued' END
    FROM (SELECT (SELECT profile_id FROM capture_active_profile WHERE singleton = 1) AS profile_id) AS active;
END;
