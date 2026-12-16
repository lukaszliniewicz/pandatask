-- Delivery metadata intentionally contains only non-secret server and lifecycle
-- information. Refresh tokens live only in the OS credential store; access
-- tokens never enter SQLite.
CREATE TABLE IF NOT EXISTS delivery_metadata (
    metadata_id INTEGER PRIMARY KEY NOT NULL CHECK (metadata_id = 1),
    base_url TEXT NOT NULL,
    refresh_keyring_account TEXT NOT NULL,
    connection_state TEXT NOT NULL CHECK (connection_state IN (
        'paired', 'offline', 'server_unavailable', 'revoked', 'credential_unavailable'
    )),
    last_error_code TEXT,
    updated_at_ms INTEGER NOT NULL
);

-- Per-step receipts make a restart after an ambiguous HTTP response safe. The
-- values are server lifecycle names/identifiers only, never capture content,
-- authorization codes, access tokens, or refresh tokens.
CREATE TABLE IF NOT EXISTS capture_delivery_receipts (
    capture_id TEXT NOT NULL REFERENCES captures(capture_id) ON DELETE CASCADE,
    step TEXT NOT NULL CHECK (step IN ('created', 'committed', 'reconciled')),
    server_capture_id TEXT NOT NULL,
    server_status TEXT NOT NULL,
    received_at_ms INTEGER NOT NULL,
    PRIMARY KEY (capture_id, step)
);

CREATE INDEX IF NOT EXISTS capture_delivery_receipts_capture
    ON capture_delivery_receipts(capture_id, received_at_ms);
