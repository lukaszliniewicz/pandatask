-- Attachment descriptors live in the encrypted capture envelope.  This table
-- deliberately keeps only opaque identifiers, exact size/digest, private blob
-- location, and resumable delivery state; no filename, media type, or role can
-- leak into SQLite pages, WAL, recovery-independent diagnostics, or UI receipts.
CREATE TABLE IF NOT EXISTS capture_attachments (
    capture_id TEXT NOT NULL REFERENCES captures(capture_id) ON DELETE CASCADE,
    attachment_id TEXT NOT NULL,
    storage_name TEXT NOT NULL UNIQUE,
    staged_name TEXT,
    expected_size INTEGER NOT NULL CHECK (expected_size BETWEEN 1 AND 268435456),
    sha256 TEXT NOT NULL CHECK (length(sha256) = 64),
    state TEXT NOT NULL CHECK (state IN ('staged', 'ready', 'acknowledged')),
    created_at_ms INTEGER NOT NULL,
    updated_at_ms INTEGER NOT NULL,
    PRIMARY KEY (capture_id, attachment_id)
);

CREATE INDEX IF NOT EXISTS capture_attachments_capture_state
    ON capture_attachments(capture_id, state);

-- An upload response is durable evidence that a specific descriptor's bytes
-- verified server-side.  Retrying an ambiguous PUT is still safe through the
-- server's per-operation idempotency key; this row prevents needless replay
-- once the response was observed locally.
CREATE TABLE IF NOT EXISTS capture_attachment_delivery_receipts (
    capture_id TEXT NOT NULL REFERENCES captures(capture_id) ON DELETE CASCADE,
    attachment_id TEXT NOT NULL,
    step TEXT NOT NULL CHECK (step IN ('uploaded', 'reconciled')),
    server_status TEXT NOT NULL,
    received_at_ms INTEGER NOT NULL,
    PRIMARY KEY (capture_id, attachment_id, step)
);
