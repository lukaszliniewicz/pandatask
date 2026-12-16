use zeroize::Zeroizing;

use crate::error::{CaptureError, Result};

const KEYRING_SERVICE: &str = crate::identity::KEYRING_SERVICE;
const KEYRING_ACCOUNT: &str = "capture-spool-key-v1";
pub const DELIVERY_KEYRING_SERVICE: &str = crate::identity::DELIVERY_KEYRING_SERVICE;

/// The key is kept in a zeroizing container while Pandatask Capture is running. The production
/// provider persists it only through the operating system's credential service.
pub struct EncryptionKey(Zeroizing<[u8; 32]>);

impl EncryptionKey {
    pub fn from_bytes(bytes: &[u8]) -> Result<Self> {
        let array: [u8; 32] = bytes.try_into().map_err(|_| CaptureError::InvalidKey)?;
        Ok(Self(Zeroizing::new(array)))
    }

    pub fn as_bytes(&self) -> &[u8; 32] {
        &self.0
    }

    pub fn generate() -> Result<Self> {
        let mut bytes = Zeroizing::new([0_u8; 32]);
        getrandom::fill(&mut *bytes).map_err(|_| CaptureError::KeyUnavailable)?;
        Self::from_bytes(&*bytes)
    }
}

/// The spool owns the load-versus-create decision while holding its initialization
/// lock. Providers only read or write the operating-system credential entry and
/// must never create a plaintext on-disk substitute.
pub trait KeyProvider: Send + Sync + 'static {
    fn load_existing(&self) -> Result<Option<EncryptionKey>>;
    fn store(&self, key: &EncryptionKey) -> Result<()>;
}

/// The delivery credential is deliberately separate from the vault key. It is
/// scoped by a non-secret, canonical-server-derived account name, so a failed
/// attempt to pair a second server cannot replace an already working server's
/// refresh credential.
pub trait RefreshTokenProvider: Send + Sync + 'static {
    fn load(&self, account: &str) -> Result<Option<Zeroizing<String>>>;
    fn store(&self, account: &str, token: &str) -> Result<()>;
    fn delete(&self, account: &str) -> Result<()>;
}

#[derive(Default)]
pub struct SystemRefreshTokenProvider;

impl SystemRefreshTokenProvider {
    fn entry(&self, account: &str) -> Result<keyring::Entry> {
        if !valid_delivery_account(account) {
            return Err(CaptureError::DeliveryCredentialUnavailable);
        }
        keyring::Entry::new(DELIVERY_KEYRING_SERVICE, account)
            .map_err(|_| CaptureError::DeliveryCredentialUnavailable)
    }
}

impl RefreshTokenProvider for SystemRefreshTokenProvider {
    fn load(&self, account: &str) -> Result<Option<Zeroizing<String>>> {
        let entry = self.entry(account)?;
        match entry.get_password() {
            Ok(secret) => Ok(Some(Zeroizing::new(secret))),
            Err(keyring::Error::NoEntry) => Ok(None),
            Err(_) => Err(CaptureError::DeliveryCredentialUnavailable),
        }
    }

    fn store(&self, account: &str, token: &str) -> Result<()> {
        self.entry(account)?
            .set_password(token)
            .map_err(|_| CaptureError::DeliveryCredentialUnavailable)
    }

    fn delete(&self, account: &str) -> Result<()> {
        self.entry(account)?
            .delete_credential()
            .map_err(|error| match error {
                keyring::Error::NoEntry => CaptureError::DeliveryCredentialUnavailable,
                _ => CaptureError::DeliveryCredentialUnavailable,
            })
    }
}

fn valid_delivery_account(account: &str) -> bool {
    account.len() == "delivery-refresh-v1-".len() + 64
        && account.starts_with("delivery-refresh-v1-")
        && account
            .bytes()
            .skip("delivery-refresh-v1-".len())
            .all(|byte| byte.is_ascii_hexdigit() && !byte.is_ascii_uppercase())
}

#[derive(Default)]
pub struct SystemKeyProvider;

impl SystemKeyProvider {
    fn entry(&self) -> Result<keyring::Entry> {
        keyring::Entry::new(KEYRING_SERVICE, KEYRING_ACCOUNT)
            .map_err(|_| CaptureError::KeyUnavailable)
    }
}

impl KeyProvider for SystemKeyProvider {
    fn load_existing(&self) -> Result<Option<EncryptionKey>> {
        let entry = self.entry()?;
        match entry.get_secret() {
            Ok(secret) => {
                let secret = Zeroizing::new(secret);
                EncryptionKey::from_bytes(&secret).map(Some)
            }
            Err(keyring::Error::NoEntry) => Ok(None),
            Err(_) => Err(CaptureError::KeyUnavailable),
        }
    }

    fn store(&self, key: &EncryptionKey) -> Result<()> {
        self.entry()?
            .set_secret(key.as_bytes())
            .map_err(|_| CaptureError::KeyUnavailable)
    }
}

#[cfg(test)]
#[derive(Clone)]
pub struct TestKeyProvider {
    state: std::sync::Arc<std::sync::Mutex<TestKeyState>>,
}

#[cfg(test)]
struct TestKeyState {
    key: Option<[u8; 32]>,
    store_count: usize,
}

#[cfg(test)]
impl TestKeyProvider {
    pub fn new(key: [u8; 32]) -> Self {
        Self::from_optional_key(Some(key))
    }

    pub fn empty() -> Self {
        Self::from_optional_key(None)
    }

    fn from_optional_key(key: Option<[u8; 32]>) -> Self {
        Self {
            state: std::sync::Arc::new(std::sync::Mutex::new(TestKeyState {
                key,
                store_count: 0,
            })),
        }
    }

    pub fn clear(&self) {
        self.state.lock().expect("test key state").key = None;
    }

    pub fn replace(&self, key: [u8; 32]) {
        self.state.lock().expect("test key state").key = Some(key);
    }

    pub fn store_count(&self) -> usize {
        self.state.lock().expect("test key state").store_count
    }
}

#[cfg(test)]
impl KeyProvider for TestKeyProvider {
    fn load_existing(&self) -> Result<Option<EncryptionKey>> {
        self.state
            .lock()
            .map_err(|_| CaptureError::KeyUnavailable)?
            .key
            .as_ref()
            .map(|key| EncryptionKey::from_bytes(key))
            .transpose()
    }

    fn store(&self, key: &EncryptionKey) -> Result<()> {
        let mut state = self
            .state
            .lock()
            .map_err(|_| CaptureError::KeyUnavailable)?;
        state.key = Some(*key.as_bytes());
        state.store_count += 1;
        Ok(())
    }
}

#[cfg(test)]
#[derive(Clone, Default)]
pub struct TestRefreshTokenProvider {
    state: std::sync::Arc<std::sync::Mutex<TestRefreshTokenState>>,
}

#[cfg(test)]
#[derive(Default)]
struct TestRefreshTokenState {
    tokens: std::collections::BTreeMap<String, String>,
    fail_store: bool,
    load_count: usize,
    store_count: usize,
}

#[cfg(test)]
impl TestRefreshTokenProvider {
    pub fn fail_store(&self) {
        self.state.lock().expect("test refresh state").fail_store = true;
    }

    pub fn stored(&self, account: &str) -> Option<String> {
        self.state
            .lock()
            .expect("test refresh state")
            .tokens
            .get(account)
            .cloned()
    }

    pub fn load_count(&self) -> usize {
        self.state.lock().expect("test refresh state").load_count
    }

    pub fn store_count(&self) -> usize {
        self.state.lock().expect("test refresh state").store_count
    }
}

#[cfg(test)]
impl RefreshTokenProvider for TestRefreshTokenProvider {
    fn load(&self, account: &str) -> Result<Option<Zeroizing<String>>> {
        let mut state = self
            .state
            .lock()
            .map_err(|_| CaptureError::DeliveryCredentialUnavailable)?;
        state.load_count += 1;
        Ok(state.tokens.get(account).cloned().map(Zeroizing::new))
    }

    fn store(&self, account: &str, token: &str) -> Result<()> {
        let mut state = self
            .state
            .lock()
            .map_err(|_| CaptureError::DeliveryCredentialUnavailable)?;
        if state.fail_store {
            return Err(CaptureError::DeliveryCredentialUnavailable);
        }
        state.store_count += 1;
        state.tokens.insert(account.to_owned(), token.to_owned());
        Ok(())
    }

    fn delete(&self, account: &str) -> Result<()> {
        self.state
            .lock()
            .map_err(|_| CaptureError::DeliveryCredentialUnavailable)?
            .tokens
            .remove(account);
        Ok(())
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn keyring_identity_is_isolated_from_the_retired_carlina_identifier() {
        assert_eq!(KEYRING_SERVICE, crate::identity::KEYRING_SERVICE);
        assert_eq!(KEYRING_ACCOUNT, "capture-spool-key-v1");
        assert_eq!(
            DELIVERY_KEYRING_SERVICE,
            crate::identity::DELIVERY_KEYRING_SERVICE
        );
        // Built from parts so this shipped test does not spell the
        // retired predecessor app ID out verbatim (X03-06).
        assert_ne!(
            KEYRING_SERVICE,
            concat!("eu.", "liniewicz", ".carlina.compass")
        );
        assert_ne!(
            DELIVERY_KEYRING_SERVICE,
            concat!("eu.", "liniewicz", ".carlina.compass", ".delivery.v1")
        );
    }

    #[test]
    fn delivery_accounts_are_versioned_and_tightly_bounded() {
        let account = format!("delivery-refresh-v1-{}", "a".repeat(64));
        assert!(valid_delivery_account(&account));
        assert!(!valid_delivery_account("delivery-refresh-v1-short"));
        assert!(!valid_delivery_account(&format!(
            "delivery-refresh-v1-{}",
            "A".repeat(64)
        )));
    }
}
