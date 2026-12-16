use chacha20poly1305::{
    XChaCha20Poly1305, XNonce,
    aead::{Aead, KeyInit, Payload},
};
use zeroize::{Zeroize, Zeroizing};

use crate::{
    error::{CaptureError, Result},
    key_store::EncryptionKey,
};

pub const PAYLOAD_VERSION: i64 = 1;
pub const NONCE_LENGTH: usize = 24;

// Legacy canary kept verbatim: the canary in an existing vault was
// sealed with these bytes, and changing them would look like a wrong key.
const SPOOL_KEY_CANARY_AAD: &[u8] = b"carlina-compass:spool-key-canary:v1";
const SPOOL_KEY_CANARY_VALUE: &[u8] = b"carlina-compass-spool-key-canary:v1";

pub struct EncryptedPayload {
    pub version: i64,
    pub nonce: Vec<u8>,
    pub ciphertext: Vec<u8>,
}

pub fn encrypt_text(key: &EncryptionKey, capture_id: &str, text: &str) -> Result<EncryptedPayload> {
    encrypt_bytes(key, capture_id, text.as_bytes())
}

pub fn encrypt_bytes(
    key: &EncryptionKey,
    capture_id: &str,
    plaintext: &[u8],
) -> Result<EncryptedPayload> {
    let cipher = XChaCha20Poly1305::new(key.as_bytes().into());
    let mut nonce = vec![0_u8; NONCE_LENGTH];
    getrandom::fill(&mut nonce).map_err(|_| CaptureError::StorageUnavailable)?;
    let nonce_for_cipher =
        XNonce::try_from(nonce.as_slice()).map_err(|_| CaptureError::StorageUnavailable)?;
    let plaintext = Zeroizing::new(plaintext.to_vec());
    let ciphertext = cipher
        .encrypt(
            &nonce_for_cipher,
            Payload {
                msg: &plaintext,
                aad: capture_id.as_bytes(),
            },
        )
        .map_err(|_| CaptureError::StorageUnavailable)?;

    Ok(EncryptedPayload {
        version: PAYLOAD_VERSION,
        nonce,
        ciphertext,
    })
}

pub fn decrypt_text(
    key: &EncryptionKey,
    capture_id: &str,
    version: i64,
    nonce: &[u8],
    ciphertext: &[u8],
) -> Result<String> {
    let mut plaintext = decrypt_bytes(key, capture_id, version, nonce, ciphertext)?;
    let decoded = std::str::from_utf8(&plaintext)
        .map(|value| value.to_owned())
        .map_err(|_| CaptureError::UnreadableCapture);
    plaintext.zeroize();
    decoded
}

pub fn decrypt_bytes(
    key: &EncryptionKey,
    capture_id: &str,
    version: i64,
    nonce: &[u8],
    ciphertext: &[u8],
) -> Result<Zeroizing<Vec<u8>>> {
    if version != PAYLOAD_VERSION || nonce.len() != NONCE_LENGTH {
        return Err(CaptureError::UnreadableCapture);
    }

    let cipher = XChaCha20Poly1305::new(key.as_bytes().into());
    let nonce_for_cipher = XNonce::try_from(nonce).map_err(|_| CaptureError::UnreadableCapture)?;
    let plaintext = cipher
        .decrypt(
            &nonce_for_cipher,
            Payload {
                msg: ciphertext,
                aad: capture_id.as_bytes(),
            },
        )
        .map_err(|_| CaptureError::UnreadableCapture)?;
    Ok(Zeroizing::new(plaintext))
}

/// This encrypts a fixed, versioned sentinel under a domain-separated AAD. It
/// is not user data and is never made available to the webview; its sole purpose
/// is proving that a returned credential-store key can read this spool.
pub fn encrypt_spool_key_canary(key: &EncryptionKey) -> Result<EncryptedPayload> {
    let cipher = XChaCha20Poly1305::new(key.as_bytes().into());
    let mut nonce = vec![0_u8; NONCE_LENGTH];
    getrandom::fill(&mut nonce).map_err(|_| CaptureError::StorageUnavailable)?;
    let nonce_for_cipher =
        XNonce::try_from(nonce.as_slice()).map_err(|_| CaptureError::StorageUnavailable)?;
    let ciphertext = cipher
        .encrypt(
            &nonce_for_cipher,
            Payload {
                msg: SPOOL_KEY_CANARY_VALUE,
                aad: SPOOL_KEY_CANARY_AAD,
            },
        )
        .map_err(|_| CaptureError::StorageUnavailable)?;

    Ok(EncryptedPayload {
        version: PAYLOAD_VERSION,
        nonce,
        ciphertext,
    })
}

pub fn verify_spool_key_canary(
    key: &EncryptionKey,
    version: i64,
    nonce: &[u8],
    ciphertext: &[u8],
) -> Result<()> {
    if version != PAYLOAD_VERSION || nonce.len() != NONCE_LENGTH {
        return Err(CaptureError::UnreadableCapture);
    }

    let cipher = XChaCha20Poly1305::new(key.as_bytes().into());
    let nonce_for_cipher = XNonce::try_from(nonce).map_err(|_| CaptureError::UnreadableCapture)?;
    let mut plaintext = cipher
        .decrypt(
            &nonce_for_cipher,
            Payload {
                msg: ciphertext,
                aad: SPOOL_KEY_CANARY_AAD,
            },
        )
        .map_err(|_| CaptureError::UnreadableCapture)?;
    let valid = plaintext.as_slice() == SPOOL_KEY_CANARY_VALUE;
    plaintext.zeroize();
    if valid {
        Ok(())
    } else {
        Err(CaptureError::UnreadableCapture)
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    fn key() -> EncryptionKey {
        EncryptionKey::from_bytes(&[9_u8; 32]).expect("fixed test key")
    }

    #[test]
    fn encrypts_and_decrypts_with_capture_bound_aad() {
        let encrypted = encrypt_text(
            &key(),
            "01993a2c-0d40-7000-9000-000000000001",
            "remember this",
        )
        .expect("encrypt");

        assert_ne!(encrypted.ciphertext, b"remember this");
        assert_eq!(encrypted.nonce.len(), NONCE_LENGTH);
        assert_eq!(
            decrypt_text(
                &key(),
                "01993a2c-0d40-7000-9000-000000000001",
                encrypted.version,
                &encrypted.nonce,
                &encrypted.ciphertext,
            )
            .expect("decrypt"),
            "remember this"
        );
    }

    #[test]
    fn refuses_corrupt_ciphertext_or_wrong_capture_id() {
        let mut encrypted = encrypt_text(&key(), "01993a2c-0d40-7000-9000-000000000001", "secret")
            .expect("encrypt");
        encrypted.ciphertext[0] ^= 0b0000_0001;

        assert_eq!(
            decrypt_text(
                &key(),
                "01993a2c-0d40-7000-9000-000000000001",
                encrypted.version,
                &encrypted.nonce,
                &encrypted.ciphertext,
            ),
            Err(CaptureError::UnreadableCapture)
        );
        assert_eq!(
            decrypt_text(
                &key(),
                "01993a2c-0d40-7000-9000-000000000002",
                encrypted.version,
                &encrypted.nonce,
                &encrypted.ciphertext,
            ),
            Err(CaptureError::UnreadableCapture)
        );
    }

    #[test]
    fn spool_key_canary_is_domain_separated_and_authenticated() {
        let encrypted = encrypt_spool_key_canary(&key()).expect("encrypt canary");

        verify_spool_key_canary(
            &key(),
            encrypted.version,
            &encrypted.nonce,
            &encrypted.ciphertext,
        )
        .expect("verify canary");
        assert_eq!(
            verify_spool_key_canary(
                &EncryptionKey::from_bytes(&[8_u8; 32]).expect("replacement key"),
                encrypted.version,
                &encrypted.nonce,
                &encrypted.ciphertext,
            ),
            Err(CaptureError::UnreadableCapture)
        );
    }
}
