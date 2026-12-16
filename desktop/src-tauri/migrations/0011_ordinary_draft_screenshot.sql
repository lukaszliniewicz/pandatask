-- Only opaque IDs are visible here. Screenshot metadata remains in the
-- authenticated draft and immutable holder envelope.
CREATE TABLE IF NOT EXISTS ordinary_draft_screenshots (
    draft_id TEXT PRIMARY KEY NOT NULL,
    capture_id TEXT UNIQUE NOT NULL REFERENCES captures(capture_id)
);
