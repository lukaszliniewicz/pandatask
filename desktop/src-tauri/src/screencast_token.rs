//! Single-use XDG ScreenCast restore tokens live in their own OS keyring entry.

use crate::error::{CaptureError, Result};
use zeroize::Zeroizing;

#[cfg(not(feature = "native-fixture"))]
const KEYRING_SERVICE: &str = crate::identity::SCREENCAST_KEYRING_SERVICE;
#[cfg(any(not(feature = "native-fixture"), test))]
const PRIMARY_ACCOUNT: &str = "restore-token";
#[cfg(any(not(feature = "native-fixture"), test))]
const RECOVERY_ACCOUNT_PREFIX: &str = "restore-token:recovery:";
const MAX_TOKEN_BYTES: usize = 4096;
#[cfg(not(feature = "native-fixture"))]
static TOKEN_OPERATION: std::sync::Mutex<()> = std::sync::Mutex::new(());

#[cfg(any(not(feature = "native-fixture"), test))]
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
enum EntryFailure {
    Unavailable,
}

#[cfg(any(not(feature = "native-fixture"), test))]
type EntryResult<T> = std::result::Result<T, EntryFailure>;

#[cfg(any(not(feature = "native-fixture"), test))]
trait RestoreTokenEntry {
    fn get_password(&self) -> EntryResult<Option<String>>;
    fn set_password(&self, token: &str) -> EntryResult<()>;
    fn delete_credential(&self) -> EntryResult<()>;
}

#[cfg(any(not(feature = "native-fixture"), test))]
fn account_for(profile: Option<&str>) -> Result<String> {
    match profile {
        None => Ok(PRIMARY_ACCOUNT.to_owned()),
        Some(profile) => {
            crate::recovery_profile::validate_identifier(profile)
                .map_err(|_| CaptureError::ScreenshotUnavailable)?;
            Ok(format!("{RECOVERY_ACCOUNT_PREFIX}{profile}"))
        }
    }
}

#[cfg(not(feature = "native-fixture"))]
struct OsKeyringEntry(keyring::Entry);

#[cfg(not(feature = "native-fixture"))]
impl OsKeyringEntry {
    fn selected() -> Result<Self> {
        let profile =
            crate::recovery_profile::selected().map_err(|_| CaptureError::ScreenshotUnavailable)?;
        let account = account_for(profile)?;
        keyring::Entry::new(KEYRING_SERVICE, &account)
            .map(Self)
            .map_err(|_| CaptureError::ScreenshotUnavailable)
    }
}

#[cfg(not(feature = "native-fixture"))]
impl RestoreTokenEntry for OsKeyringEntry {
    fn get_password(&self) -> EntryResult<Option<String>> {
        match self.0.get_password() {
            Ok(token) => Ok(Some(token)),
            Err(keyring::Error::NoEntry) => Ok(None),
            Err(_) => Err(EntryFailure::Unavailable),
        }
    }

    fn set_password(&self, token: &str) -> EntryResult<()> {
        self.0
            .set_password(token)
            .map_err(|_| EntryFailure::Unavailable)
    }

    fn delete_credential(&self) -> EntryResult<()> {
        self.0
            .delete_credential()
            .map_err(|_| EntryFailure::Unavailable)
    }
}

fn validate_token(token: &str) -> Result<()> {
    if token.is_empty() || token.len() > MAX_TOKEN_BYTES {
        return Err(CaptureError::ScreenshotUnavailable);
    }
    Ok(())
}

#[cfg(any(not(feature = "native-fixture"), test))]
fn take_from(entry: &impl RestoreTokenEntry) -> Result<Option<Zeroizing<String>>> {
    let Some(token) = entry
        .get_password()
        .map_err(|_| CaptureError::ScreenshotUnavailable)?
    else {
        return Ok(None);
    };

    // Move the keyring value into zeroizing storage before validating or deleting it.
    let token = Zeroizing::new(token);
    if validate_token(&token).is_err() {
        // Invalid values must never be returned. Removal is best-effort because the
        // error result is the same whether or not the keyring can remove the value.
        let _ = entry.delete_credential();
        return Err(CaptureError::ScreenshotUnavailable);
    }

    entry
        .delete_credential()
        .map_err(|_| CaptureError::ScreenshotUnavailable)?;
    Ok(Some(token))
}

#[cfg(any(not(feature = "native-fixture"), test))]
fn store_in(entry: &impl RestoreTokenEntry, token: &str) -> Result<()> {
    validate_token(token)?;
    entry
        .set_password(token)
        .map_err(|_| CaptureError::ScreenshotUnavailable)
}

#[cfg(feature = "native-fixture")]
pub(crate) fn take_restore_token() -> Result<Option<Zeroizing<String>>> {
    Ok(None)
}

#[cfg(not(feature = "native-fixture"))]
pub(crate) fn take_restore_token() -> Result<Option<Zeroizing<String>>> {
    // A blocking keyring worker can outlive cancellation of its IPC future.
    // Serialize get/delete/replace independently of the screenshot window lease.
    let _operation = TOKEN_OPERATION
        .lock()
        .map_err(|_| CaptureError::ScreenshotUnavailable)?;
    take_from(&OsKeyringEntry::selected()?)
}

#[cfg(feature = "native-fixture")]
pub(crate) fn store_restore_token(token: &str) -> Result<()> {
    validate_token(token)
}

#[cfg(not(feature = "native-fixture"))]
pub(crate) fn store_restore_token(token: &str) -> Result<()> {
    validate_token(token)?;
    let _operation = TOKEN_OPERATION
        .lock()
        .map_err(|_| CaptureError::ScreenshotUnavailable)?;
    store_in(&OsKeyringEntry::selected()?, token)
}

#[cfg(test)]
mod tests {
    use std::cell::{Cell, RefCell};

    use super::*;

    const FIRST_PROFILE: &str = "01993a2c-0d40-7000-9000-000000000501";
    const SECOND_PROFILE: &str = "550e8400-e29b-41d4-a716-446655440000";

    #[derive(Default)]
    struct FakeEntry {
        token: RefCell<Option<String>>,
        fail_get: Cell<bool>,
        fail_set: Cell<bool>,
        fail_delete: Cell<bool>,
    }

    impl RestoreTokenEntry for FakeEntry {
        fn get_password(&self) -> EntryResult<Option<String>> {
            if self.fail_get.get() {
                return Err(EntryFailure::Unavailable);
            }
            Ok(self.token.borrow().clone())
        }

        fn set_password(&self, token: &str) -> EntryResult<()> {
            if self.fail_set.get() {
                return Err(EntryFailure::Unavailable);
            }
            *self.token.borrow_mut() = Some(token.to_owned());
            Ok(())
        }

        fn delete_credential(&self) -> EntryResult<()> {
            if self.fail_delete.get() {
                return Err(EntryFailure::Unavailable);
            }
            self.token.borrow_mut().take();
            Ok(())
        }
    }

    #[test]
    fn missing_entry_returns_none() {
        assert!(take_from(&FakeEntry::default()).unwrap().is_none());
    }

    #[test]
    fn store_replaces_and_take_preserves_exact_token_characters() {
        let entry = FakeEntry::default();
        let first = "first-token";
        let exact = "  second/opaque\tvalue\n";

        store_in(&entry, first).unwrap();
        store_in(&entry, exact).unwrap();
        assert_eq!(entry.token.borrow().as_deref(), Some(exact));

        let taken = take_from(&entry).unwrap().expect("stored token");
        assert_eq!(taken.as_str(), exact);
        assert!(entry.token.borrow().is_none());
    }

    #[test]
    fn delete_failure_never_returns_the_token() {
        let entry = FakeEntry::default();
        store_in(&entry, "synthetic-token").unwrap();
        entry.fail_delete.set(true);

        assert!(matches!(
            take_from(&entry),
            Err(CaptureError::ScreenshotUnavailable)
        ));
        assert_eq!(entry.token.borrow().as_deref(), Some("synthetic-token"));
    }

    #[test]
    fn empty_and_oversized_tokens_are_rejected() {
        let entry = FakeEntry::default();
        assert_eq!(
            store_in(&entry, ""),
            Err(CaptureError::ScreenshotUnavailable)
        );
        assert_eq!(
            store_in(&entry, &"x".repeat(MAX_TOKEN_BYTES + 1)),
            Err(CaptureError::ScreenshotUnavailable)
        );
        assert!(entry.token.borrow().is_none());

        let maximum_byte_length = "é".repeat(MAX_TOKEN_BYTES / "é".len());
        assert_eq!(store_in(&entry, &maximum_byte_length), Ok(()));
        assert_eq!(
            entry.token.borrow().as_deref(),
            Some(maximum_byte_length.as_str())
        );

        for invalid in [String::new(), "x".repeat(MAX_TOKEN_BYTES + 1)] {
            *entry.token.borrow_mut() = Some(invalid);
            assert!(matches!(
                take_from(&entry),
                Err(CaptureError::ScreenshotUnavailable)
            ));
            assert!(entry.token.borrow().is_none());
        }
    }

    #[test]
    fn primary_and_recovery_profiles_use_distinct_validated_accounts() {
        assert_eq!(account_for(None).unwrap(), PRIMARY_ACCOUNT);
        let first = account_for(Some(FIRST_PROFILE)).unwrap();
        let second = account_for(Some(SECOND_PROFILE)).unwrap();
        assert_eq!(first, format!("{RECOVERY_ACCOUNT_PREFIX}{FIRST_PROFILE}"));
        assert_eq!(second, format!("{RECOVERY_ACCOUNT_PREFIX}{SECOND_PROFILE}"));
        assert_ne!(first, PRIMARY_ACCOUNT);
        assert_ne!(first, second);
        assert_eq!(
            account_for(Some("../restore-token")),
            Err(CaptureError::ScreenshotUnavailable)
        );
    }

    #[test]
    fn backend_failures_are_redacted() {
        let entry = FakeEntry::default();
        entry.fail_get.set(true);
        assert!(matches!(
            take_from(&entry),
            Err(CaptureError::ScreenshotUnavailable)
        ));

        entry.fail_get.set(false);
        entry.fail_set.set(true);
        assert_eq!(
            store_in(&entry, "synthetic-token"),
            Err(CaptureError::ScreenshotUnavailable)
        );
    }

    #[cfg(feature = "native-fixture")]
    #[test]
    fn fixture_build_bypasses_keyring_and_still_validates_stored_values() {
        assert!(take_restore_token().unwrap().is_none());
        assert_eq!(store_restore_token("synthetic-token"), Ok(()));
        assert_eq!(
            store_restore_token(""),
            Err(CaptureError::ScreenshotUnavailable)
        );
    }
}
