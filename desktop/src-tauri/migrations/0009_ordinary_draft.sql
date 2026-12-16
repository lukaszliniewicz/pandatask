-- The singleton slot stores only opaque identity, revision and authenticated
-- ciphertext. Draft text and paste evidence never enter SQLite plaintext.
CREATE TABLE IF NOT EXISTS ordinary_draft_slot (
    slot SMALLINT PRIMARY KEY NOT NULL CHECK (slot = 1),
    draft_id TEXT NOT NULL,
    revision INTEGER NOT NULL CHECK (revision >= 0),
    payload_version INTEGER NOT NULL CHECK (payload_version = 1),
    nonce BLOB NOT NULL,
    ciphertext BLOB NOT NULL
);
