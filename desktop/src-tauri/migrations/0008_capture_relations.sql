-- Paired screenshot annotations keep their relation semantics encrypted in
-- the immutable child capture envelope. This delivery journal intentionally
-- contains opaque IDs and lifecycle state only: never drafts, capture text,
-- filenames, media types, or attachment metadata.
CREATE TABLE IF NOT EXISTS pending_annotation_intents (
    parent_capture_id TEXT PRIMARY KEY NOT NULL REFERENCES captures(capture_id),
    intent_id TEXT NOT NULL UNIQUE,
    mode TEXT NOT NULL CHECK (mode IN ('write', 'speak')),
    draft_version INTEGER,
    draft_nonce BLOB,
    draft_ciphertext BLOB,
    created_at_ms INTEGER NOT NULL,
    updated_at_ms INTEGER NOT NULL,
    consumed_at_ms INTEGER,
    discarded_at_ms INTEGER,
    CHECK (
        (mode = 'write' AND draft_version IS NOT NULL AND draft_nonce IS NOT NULL AND draft_ciphertext IS NOT NULL)
        OR (mode = 'speak' AND draft_version IS NULL AND draft_nonce IS NULL AND draft_ciphertext IS NULL)
    ),
    CHECK (NOT (consumed_at_ms IS NOT NULL AND discarded_at_ms IS NOT NULL))
);

CREATE INDEX IF NOT EXISTS pending_annotation_intents_active
    ON pending_annotation_intents(created_at_ms)
    WHERE consumed_at_ms IS NULL AND discarded_at_ms IS NULL;

CREATE TABLE IF NOT EXISTS capture_relations (
    relation_id TEXT PRIMARY KEY NOT NULL,
    parent_capture_id TEXT NOT NULL REFERENCES captures(capture_id),
    child_capture_id TEXT NOT NULL UNIQUE REFERENCES captures(capture_id),
    kind TEXT NOT NULL CHECK (kind = 'annotation'),
    created_at_ms INTEGER NOT NULL,
    updated_at_ms INTEGER NOT NULL,
    delivery_state TEXT NOT NULL CHECK (delivery_state IN ('pending', 'sending', 'sent', 'failed')),
    attempt_count INTEGER NOT NULL DEFAULT 0 CHECK (attempt_count >= 0),
    next_attempt_at_ms INTEGER,
    last_error_code TEXT,
    server_relation_id TEXT,
    acknowledged_at_ms INTEGER,
    CHECK (parent_capture_id != child_capture_id)
);

CREATE INDEX IF NOT EXISTS capture_relations_pending_delivery
    ON capture_relations(delivery_state, next_attempt_at_ms)
    WHERE delivery_state IN ('pending', 'failed');

CREATE TABLE IF NOT EXISTS capture_relation_delivery_receipts (
    relation_id TEXT NOT NULL REFERENCES capture_relations(relation_id) ON DELETE CASCADE,
    step TEXT NOT NULL CHECK (step IN ('committed', 'reconciled')),
    server_relation_id TEXT NOT NULL,
    server_status TEXT NOT NULL,
    received_at_ms INTEGER NOT NULL,
    PRIMARY KEY (relation_id, step)
);
