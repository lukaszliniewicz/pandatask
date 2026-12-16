CREATE TABLE IF NOT EXISTS spool_key_canary (
    canary_id INTEGER PRIMARY KEY NOT NULL CHECK (canary_id = 1),
    payload_version INTEGER NOT NULL CHECK (payload_version = 1),
    payload_nonce BLOB NOT NULL,
    payload_ciphertext BLOB NOT NULL
);
