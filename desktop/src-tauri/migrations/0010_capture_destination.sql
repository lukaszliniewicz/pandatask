-- Destination identity/configuration and exact requests stay authenticated and
-- encrypted. Only opaque IDs, lifecycle metadata and verified receipt IDs are
-- represented outside ciphertext.
CREATE TABLE IF NOT EXISTS capture_connection_profiles (
    profile_id TEXT PRIMARY KEY NOT NULL,
    payload_version INTEGER NOT NULL CHECK (payload_version = 1),
    payload_nonce BLOB NOT NULL,
    payload_ciphertext BLOB NOT NULL
);

CREATE TABLE IF NOT EXISTS capture_active_profile (
    singleton INTEGER PRIMARY KEY NOT NULL CHECK (singleton = 1),
    profile_id TEXT REFERENCES capture_connection_profiles(profile_id)
);

CREATE TABLE IF NOT EXISTS capture_destinations (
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

-- Every preexisting capture requires deliberate assignment, irrespective of
-- legacy server authority or delivery receipts.
INSERT INTO capture_destinations (capture_id, profile_id, state)
SELECT capture_id, NULL, 'protected_local' FROM captures WHERE true
ON CONFLICT(capture_id) DO NOTHING;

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
