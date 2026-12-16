CREATE TABLE IF NOT EXISTS spool_metadata (
    key TEXT PRIMARY KEY NOT NULL,
    value TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS captures (
    capture_id TEXT PRIMARY KEY NOT NULL,
    device_id TEXT NOT NULL,
    idempotency_key TEXT NOT NULL UNIQUE,
    created_at_ms INTEGER NOT NULL,
    updated_at_ms INTEGER NOT NULL,
    payload_version INTEGER NOT NULL CHECK (payload_version = 1),
    payload_nonce BLOB NOT NULL,
    payload_ciphertext BLOB NOT NULL,
    delivery_state TEXT NOT NULL CHECK (delivery_state IN ('pending', 'sending', 'sent', 'failed')),
    attempt_count INTEGER NOT NULL DEFAULT 0 CHECK (attempt_count >= 0),
    next_attempt_at_ms INTEGER,
    last_error_code TEXT,
    server_capture_id TEXT,
    acknowledged_at_ms INTEGER,
    deleted_at_ms INTEGER
);

CREATE INDEX IF NOT EXISTS captures_for_device_recent
    ON captures(device_id, deleted_at_ms, created_at_ms DESC);

CREATE INDEX IF NOT EXISTS captures_pending_delivery
    ON captures(delivery_state, next_attempt_at_ms)
    WHERE deleted_at_ms IS NULL;
