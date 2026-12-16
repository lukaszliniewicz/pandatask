//! Production uses the OS vault. An explicit debug-only fixture build is confined
//! to a named temporary profile and never creates or reads an OS credential.
#[cfg(not(feature = "native-fixture"))]
pub struct DesktopKeyProvider {
    profile: VaultProfile,
}

#[cfg(not(feature = "native-fixture"))]
enum VaultProfile {
    Primary(crate::key_store::SystemKeyProvider),
    Recovery { account: String },
}

#[cfg(not(feature = "native-fixture"))]
const RECOVERY_KEYRING_SERVICE: &str = crate::identity::KEYRING_SERVICE;

#[cfg(not(feature = "native-fixture"))]
fn recovery_keyring_account(profile: &str) -> crate::error::Result<String> {
    crate::recovery_profile::validate_identifier(profile)?;
    Ok(format!("capture-spool-key-v1:recovery:{profile}"))
}

#[cfg(not(feature = "native-fixture"))]
impl DesktopKeyProvider {
    pub fn new() -> crate::error::Result<Self> {
        validate_environment()?;
        Self::for_profile(crate::recovery_profile::selected()?)
    }

    fn for_profile(profile: Option<&str>) -> crate::error::Result<Self> {
        let profile = match profile {
            Some(profile) => VaultProfile::Recovery {
                account: recovery_keyring_account(profile)?,
            },
            None => VaultProfile::Primary(crate::key_store::SystemKeyProvider),
        };
        Ok(Self { profile })
    }

    fn recovery_entry(account: &str) -> crate::error::Result<keyring::Entry> {
        keyring::Entry::new(RECOVERY_KEYRING_SERVICE, account)
            .map_err(|_| crate::error::CaptureError::KeyUnavailable)
    }
}

#[cfg(not(feature = "native-fixture"))]
impl crate::key_store::KeyProvider for DesktopKeyProvider {
    fn load_existing(&self) -> crate::error::Result<Option<crate::key_store::EncryptionKey>> {
        use crate::{error::CaptureError, key_store::EncryptionKey};
        match &self.profile {
            VaultProfile::Primary(provider) => provider.load_existing(),
            VaultProfile::Recovery { account } => {
                match Self::recovery_entry(account)?.get_secret() {
                    Ok(secret) => {
                        let secret = zeroize::Zeroizing::new(secret);
                        EncryptionKey::from_bytes(&secret).map(Some)
                    }
                    Err(keyring::Error::NoEntry) => Ok(None),
                    Err(_) => Err(CaptureError::KeyUnavailable),
                }
            }
        }
    }

    fn store(&self, key: &crate::key_store::EncryptionKey) -> crate::error::Result<()> {
        match &self.profile {
            VaultProfile::Primary(provider) => provider.store(key),
            VaultProfile::Recovery { account } => Self::recovery_entry(account)?
                .set_secret(key.as_bytes())
                .map_err(|_| crate::error::CaptureError::KeyUnavailable),
        }
    }
}

#[cfg(all(feature = "native-fixture", not(debug_assertions)))]
compile_error!("native-fixture must never be enabled in a release artifact");

#[cfg(feature = "native-fixture")]
pub struct DesktopKeyProvider;

#[cfg(feature = "native-fixture")]
impl DesktopKeyProvider {
    pub fn new() -> crate::error::Result<Self> {
        validate_environment()?;
        // selected() rejects explicit recovery profiles in fixture builds.
        crate::recovery_profile::selected()?;
        Ok(Self)
    }
}

#[cfg(feature = "native-fixture")]
impl crate::key_store::KeyProvider for DesktopKeyProvider {
    fn load_existing(&self) -> crate::error::Result<Option<crate::key_store::EncryptionKey>> {
        Ok(Some(crate::key_store::EncryptionKey::from_bytes(
            &[42; 32],
        )?))
    }
    fn store(&self, _key: &crate::key_store::EncryptionKey) -> crate::error::Result<()> {
        Err(crate::error::CaptureError::KeyUnavailable)
    }
}

pub fn validate_environment() -> crate::error::Result<()> {
    #[cfg(feature = "native-fixture")]
    {
        use crate::error::CaptureError;
        use std::{os::unix::fs::MetadataExt, path::PathBuf};
        let root = PathBuf::from(
            std::env::var_os("PANDATASK_CAPTURE_FIXTURE_ROOT")
                .ok_or(CaptureError::StorageUnavailable)?,
        );
        let parent = std::env::temp_dir()
            .canonicalize()
            .map_err(|_| CaptureError::StorageUnavailable)?;
        let metadata =
            std::fs::symlink_metadata(&root).map_err(|_| CaptureError::StorageUnavailable)?;
        if !metadata.is_dir()
            || metadata.file_type().is_symlink()
            || metadata.uid() != rustix::process::getuid().as_raw()
            || metadata.mode() & 0o077 != 0
            || root.parent() != Some(parent.as_path())
            || !root
                .file_name()
                .and_then(|s| s.to_str())
                .is_some_and(|s| s.starts_with("pandatask-capture-fixture-"))
            || std::env::var_os("XDG_DATA_HOME") != Some(root.join("data").into_os_string())
            || std::env::var_os("XDG_CONFIG_HOME") != Some(root.join("config").into_os_string())
        {
            return Err(CaptureError::StorageUnavailable);
        }
    }
    Ok(())
}

#[cfg(all(test, not(feature = "native-fixture")))]
mod tests {
    use super::*;

    #[test]
    fn recovery_profile_key_accounts_are_deterministic_distinct_and_narrow() {
        let first = "01993a2c-0d40-7000-9000-000000000501";
        let second = "550e8400-e29b-41d4-a716-446655440000";
        let first_account = recovery_keyring_account(first).expect("first account");
        assert_eq!(
            first_account,
            format!("capture-spool-key-v1:recovery:{first}")
        );
        assert_eq!(
            recovery_keyring_account(first).expect("repeat"),
            first_account
        );
        assert_ne!(
            recovery_keyring_account(second).expect("second account"),
            first_account
        );
        assert_ne!(first_account, "capture-spool-key-v1");
        assert_eq!(RECOVERY_KEYRING_SERVICE, crate::identity::KEYRING_SERVICE);
        assert!(recovery_keyring_account("../capture-spool-key-v1").is_err());
    }

    #[test]
    fn recovery_profile_provider_construction_selects_one_account_without_vault_access() {
        let primary = DesktopKeyProvider::for_profile(None).expect("primary provider");
        assert!(matches!(primary.profile, VaultProfile::Primary(_)));
        let profile = "01993a2c-0d40-7000-9000-000000000501";
        let recovery = DesktopKeyProvider::for_profile(Some(profile)).expect("recovery provider");
        assert!(
            matches!(recovery.profile, VaultProfile::Recovery { account }
            if account == format!("capture-spool-key-v1:recovery:{profile}"))
        );
        assert!(DesktopKeyProvider::for_profile(Some("invalid")).is_err());
    }
}
