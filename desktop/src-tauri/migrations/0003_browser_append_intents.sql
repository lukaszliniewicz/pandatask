CREATE TABLE IF NOT EXISTS append_intents (
    capture_id TEXT PRIMARY KEY NOT NULL REFERENCES captures(capture_id),
    created_at_ms INTEGER NOT NULL,
    acknowledged_at_ms INTEGER
);

CREATE INDEX IF NOT EXISTS append_intents_pending
    ON append_intents(acknowledged_at_ms, created_at_ms)
    WHERE acknowledged_at_ms IS NULL;
