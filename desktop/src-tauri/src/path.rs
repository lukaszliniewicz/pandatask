use std::path::{Path, PathBuf};

use crate::error::{CaptureError, Result};

/// This is deliberately the Tauri bundle identifier, not the display name.
/// The value comes from desktop/identity.json via crate::identity.
pub const CAPTURE_APP_IDENTIFIER: &str = crate::identity::APP_ID;
pub const CAPTURE_SPOOL_FILE_NAME: &str = "capture-spool.sqlite3";

/// Matches Tauri 2.11.5's `app_data_dir`: the `dirs` crate's platform data
/// location plus the identifier, keeping the desktop spool under the bundle's
/// application identity.
pub fn capture_app_data_dir() -> Result<PathBuf> {
    resolve_app_dir(dirs::data_dir(), crate::recovery_profile::selected()?)
}

/// Non-secret desktop presentation preferences intentionally use the XDG
/// config boundary, not the encrypted capture-spool data directory.
pub fn capture_config_dir() -> Result<PathBuf> {
    resolve_app_dir(dirs::config_dir(), crate::recovery_profile::selected()?)
}

fn resolve_app_dir(base: Option<PathBuf>, recovery_profile: Option<&str>) -> Result<PathBuf> {
    let path = base
        .filter(|path| path.is_absolute())
        .map(|path| path.join(CAPTURE_APP_IDENTIFIER))
        .ok_or(CaptureError::StorageUnavailable)?;
    match recovery_profile {
        Some(profile) => {
            crate::recovery_profile::validate_identifier(profile)?;
            Ok(path.join("recovery-profiles").join(profile))
        }
        None => Ok(path),
    }
}

#[cfg(all(test, target_os = "linux"))]
fn linux_dirs_data_dir(xdg_data_home: Option<&Path>, home: Option<&Path>) -> Option<PathBuf> {
    xdg_data_home
        .filter(|path| path.is_absolute())
        .map(Path::to_path_buf)
        .or_else(|| {
            home.filter(|path| path.is_absolute())
                .map(|path| path.join(".local/share"))
        })
}

pub fn capture_spool_path(app_data_dir: impl AsRef<Path>) -> PathBuf {
    app_data_dir.as_ref().join(CAPTURE_SPOOL_FILE_NAME)
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn test_paths_are_injected_without_changing_the_platform_location() {
        let directory = tempfile::tempdir().expect("temporary directory");
        assert_eq!(
            capture_spool_path(directory.path()),
            directory.path().join(CAPTURE_SPOOL_FILE_NAME)
        );
        assert_eq!(
            resolve_app_dir(Some(directory.path().to_path_buf()), None).expect("absolute"),
            directory.path().join(CAPTURE_APP_IDENTIFIER)
        );
        assert_eq!(CAPTURE_APP_IDENTIFIER, crate::identity::APP_ID);
        assert!(resolve_app_dir(Some(PathBuf::from("relative")), None).is_err());
    }

    #[test]
    fn recovery_profile_paths_are_explicit_distinct_and_confined_beneath_primary() {
        let directory = tempfile::tempdir().expect("directory");
        let data = directory.path().join("data");
        let config = directory.path().join("config");
        let profile = "01993a2c-0d40-7000-9000-000000000501";
        for base in [data, config] {
            let primary = resolve_app_dir(Some(base.clone()), None).expect("primary");
            let recovery = resolve_app_dir(Some(base), Some(profile)).expect("recovery");
            assert_eq!(recovery, primary.join("recovery-profiles").join(profile));
            assert_ne!(recovery, primary);
            assert_eq!(
                capture_spool_path(&recovery),
                recovery.join(CAPTURE_SPOOL_FILE_NAME)
            );
            assert!(!primary.exists());
            assert!(!recovery.exists());
        }
        assert!(resolve_app_dir(Some(directory.path().to_path_buf()), Some("../primary")).is_err());
        assert!(resolve_app_dir(None, Some(profile)).is_err());
    }

    #[cfg(target_os = "linux")]
    #[test]
    fn linux_relative_xdg_falls_back_without_mutating_process_environment() {
        let home = Path::new("/srv/capture-test");
        assert_eq!(
            linux_dirs_data_dir(Some(Path::new("relative-xdg")), Some(home)),
            Some(home.join(".local/share"))
        );
        assert_eq!(
            linux_dirs_data_dir(Some(Path::new("/var/lib/xdg")), Some(home)),
            Some(PathBuf::from("/var/lib/xdg"))
        );
    }
}
