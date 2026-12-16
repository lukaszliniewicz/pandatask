//! An explicitly selected, independent local recovery profile. Selection never
//! reads environment switches, migrates a profile, or accesses a credential.
use std::{ffi::OsStr, sync::OnceLock};

use crate::error::{CaptureError, Result};

static SELECTED: OnceLock<Result<Option<String>>> = OnceLock::new();

pub fn selected() -> Result<Option<&'static str>> {
    match SELECTED.get_or_init(|| {
        let profile = parse_args(std::env::args_os().skip(1))?;
        validate_build_selection(profile.as_deref(), cfg!(feature = "native-fixture"))?;
        Ok(profile)
    }) {
        Ok(profile) => Ok(profile.as_deref()),
        Err(_) => Err(CaptureError::StorageUnavailable),
    }
}

pub(crate) fn validate_identifier(value: &str) -> Result<()> {
    let uuid = uuid::Uuid::parse_str(value).map_err(|_| CaptureError::StorageUnavailable)?;
    if uuid.to_string() != value {
        return Err(CaptureError::StorageUnavailable);
    }
    Ok(())
}

fn validate_build_selection(profile: Option<&str>, native_fixture: bool) -> Result<()> {
    if native_fixture && profile.is_some() {
        return Err(CaptureError::StorageUnavailable);
    }
    Ok(())
}

/// `args` excludes the executable. Unknown application arguments are ignored;
/// a malformed recovery selector can never quietly choose the primary profile.
pub(crate) fn parse_args<I, S>(args: I) -> Result<Option<String>>
where
    I: IntoIterator<Item = S>,
    S: AsRef<OsStr>,
{
    let mut args = args.into_iter();
    let mut profile = None;
    while let Some(argument) = args.next() {
        let value = if argument.as_ref() == OsStr::new("--recovery-profile") {
            Some(
                args.next()
                    .ok_or(CaptureError::StorageUnavailable)?
                    .as_ref()
                    .to_str()
                    .ok_or(CaptureError::StorageUnavailable)?
                    .to_owned(),
            )
        } else {
            argument
                .as_ref()
                .to_str()
                .and_then(|value| value.strip_prefix("--recovery-profile="))
                .map(str::to_owned)
        };
        if let Some(value) = value {
            if profile.is_some() {
                return Err(CaptureError::StorageUnavailable);
            }
            validate_identifier(&value)?;
            profile = Some(value);
        }
    }
    Ok(profile)
}

#[cfg(test)]
mod tests {
    use super::*;

    const PROFILE: &str = "01993a2c-0d40-7000-9000-000000000501";

    #[test]
    fn recovery_profile_default_and_unknown_arguments_leave_primary_selected() {
        assert_eq!(parse_args::<_, &str>([]), Ok(None));
        assert_eq!(
            parse_args(["--unknown", "value", "--recovery-profile-other"]),
            Ok(None)
        );
    }

    #[test]
    fn recovery_profile_accepts_canonical_uuid_versions_and_both_explicit_forms() {
        for value in [
            PROFILE,
            "550e8400-e29b-41d4-a716-446655440000",
            "00000000-0000-0000-0000-000000000000",
        ] {
            assert_eq!(
                parse_args(["--recovery-profile", value]),
                Ok(Some(value.to_owned()))
            );
            assert_eq!(
                parse_args([format!("--recovery-profile={value}")]),
                Ok(Some(value.to_owned()))
            );
        }
        assert_eq!(
            parse_args(["--unknown", "--recovery-profile", PROFILE, "another"]),
            Ok(Some(PROFILE.to_owned()))
        );
    }

    #[test]
    fn recovery_profile_missing_invalid_noncanonical_and_duplicate_flags_fail_closed() {
        for arguments in [
            vec!["--recovery-profile"],
            vec!["--recovery-profile="],
            vec!["--recovery-profile", "--unknown"],
            vec!["--recovery-profile", "../old-profile"],
            vec!["--recovery-profile", "01993A2C-0D40-7000-9000-000000000501"],
            vec!["--recovery-profile", "01993a2c0d4070009000000000000501"],
            vec![
                "--recovery-profile",
                "{01993a2c-0d40-7000-9000-000000000501}",
            ],
            vec!["--recovery-profile", PROFILE, "--recovery-profile", PROFILE],
            vec![
                "--recovery-profile",
                PROFILE,
                "--recovery-profile=550e8400-e29b-41d4-a716-446655440000",
            ],
        ] {
            assert_eq!(parse_args(arguments), Err(CaptureError::StorageUnavailable));
        }
    }

    #[cfg(unix)]
    #[test]
    fn recovery_profile_non_utf8_value_fails_without_process_environment_changes() {
        use std::{ffi::OsString, os::unix::ffi::OsStringExt};
        assert_eq!(
            parse_args([
                OsString::from("--recovery-profile"),
                OsString::from_vec(vec![0xff])
            ]),
            Err(CaptureError::StorageUnavailable)
        );
        assert_eq!(parse_args([OsString::from_vec(vec![0xff])]), Ok(None));
    }

    #[test]
    fn recovery_profile_fixture_selection_is_rejected_before_any_vault_access() {
        assert_eq!(validate_build_selection(None, true), Ok(()));
        assert_eq!(
            validate_build_selection(Some(PROFILE), true),
            Err(CaptureError::StorageUnavailable)
        );
        assert_eq!(validate_build_selection(Some(PROFILE), false), Ok(()));
    }
}
