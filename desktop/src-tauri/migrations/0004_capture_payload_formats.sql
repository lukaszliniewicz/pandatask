-- Absence intentionally means historical bare UTF-8 text. New encrypted
-- capture envelopes always get an explicit row; readers never infer it from
-- plaintext bytes because legacy text can begin with the envelope magic.
CREATE TABLE IF NOT EXISTS capture_payload_formats (
    capture_id TEXT PRIMARY KEY REFERENCES captures(capture_id) ON DELETE CASCADE,
    payload_format TEXT NOT NULL CHECK (payload_format = 'envelope_v1')
);
