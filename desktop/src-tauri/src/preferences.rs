//! Small, non-secret desktop presentation preferences.
//!
//! This deliberately lives outside the encrypted capture spool: it contains
//! only versioned window presentation choices and is validated before the
//! spool is opened. A malformed or unsafe preferences file therefore fails
//! startup without attempting to repair, migrate, or otherwise touch captures.

use std::{
    fs::{self, File, OpenOptions},
    io::{Read, Write},
    path::{Path, PathBuf},
};

use serde::{Deserialize, Serialize};

use crate::error::{CaptureError, Result};

const PREFERENCES_FILE_NAME: &str = "preferences.json";
const PREFERENCES_VERSION: u8 = 1;
const MAX_PREFERENCES_BYTES: u64 = 4 * 1024;
pub const EXPANDED_MIN_WIDTH: f64 = 352.0;
pub const EXPANDED_MIN_HEIGHT: f64 = 252.0;
pub const EXPANDED_MAX_WIDTH: f64 = 1_600.0;
pub const EXPANDED_MAX_HEIGHT: f64 = 1_200.0;

#[derive(Clone, Debug, PartialEq, Serialize, Deserialize)]
#[serde(rename_all = "camelCase", deny_unknown_fields)]
pub struct Preferences {
    version: u8,
    pub always_on_top: bool,
    pub start_hidden_when_autostarted: bool,
    pub remember_expanded_size: bool,
    pub expanded_width: f64,
    pub expanded_height: f64,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    pub client_name: Option<String>,
}

#[derive(Clone, Debug, Default, Deserialize)]
#[serde(rename_all = "camelCase", deny_unknown_fields)]
pub struct PreferencesUpdate {
    pub always_on_top: Option<bool>,
    pub start_hidden_when_autostarted: Option<bool>,
    pub remember_expanded_size: Option<bool>,
    pub client_name: Option<String>,
}

impl Default for Preferences {
    fn default() -> Self {
        Self {
            version: PREFERENCES_VERSION,
            always_on_top: true,
            start_hidden_when_autostarted: false,
            remember_expanded_size: true,
            expanded_width: 380.0,
            expanded_height: 420.0,
            client_name: None,
        }
    }
}

/// The name the system uses for this computer, without its domain. A name every
/// fresh installation has says nothing and is left out.
fn computer_name(raw: &str) -> Option<String> {
    let name = raw.trim().split('.').next().unwrap_or_default();
    (!name.eq_ignore_ascii_case("localhost") && crate::capture::validate_client_name(name).is_ok())
        .then(|| name.to_owned())
}

impl Preferences {
    /// The name new captures carry: the chosen one, or else the system's.
    pub fn effective_client_name(&self) -> Option<String> {
        self.client_name.clone().or_else(|| {
            std::fs::read_to_string("/proc/sys/kernel/hostname")
                .ok()
                .and_then(|name| computer_name(&name))
        })
    }

    pub fn validate(&self) -> Result<()> {
        if self.version != PREFERENCES_VERSION
            || !valid_width(self.expanded_width)
            || !valid_height(self.expanded_height)
        {
            return Err(CaptureError::StorageUnavailable);
        }
        if let Some(client_name) = self.client_name.as_deref() {
            crate::capture::validate_client_name(client_name)
                .map_err(|_| CaptureError::StorageUnavailable)?;
        }
        Ok(())
    }

    pub fn apply_update(&mut self, update: PreferencesUpdate) -> Result<()> {
        if let Some(value) = update.always_on_top {
            self.always_on_top = value;
        }
        if let Some(value) = update.start_hidden_when_autostarted {
            self.start_hidden_when_autostarted = value;
        }
        if let Some(value) = update.remember_expanded_size {
            self.remember_expanded_size = value;
        }
        if let Some(value) = update.client_name {
            if value.is_empty() {
                self.client_name = None;
            } else {
                crate::capture::validate_client_name(&value)?;
                self.client_name = Some(value);
            }
        }
        Ok(())
    }

    pub fn set_expanded_size(&mut self, width: f64, height: f64) -> Result<()> {
        if !valid_width(width) || !valid_height(height) {
            return Err(CaptureError::StorageUnavailable);
        }
        self.expanded_width = width;
        self.expanded_height = height;
        Ok(())
    }
}

/// Owns one validated document and its exact XDG-owned filename. It never
/// exposes an arbitrary caller-provided path to the webview command surface.
pub struct PreferencesStore {
    path: PathBuf,
    preferences: Preferences,
    panel_markup_open: bool,
    /// The size markup last gave the panel. A window can still report it for a
    /// moment after it was closed and opened again.
    markup_size: Option<(f64, f64)>,
}

impl PreferencesStore {
    pub fn open() -> Result<Self> {
        let config_root = crate::path::capture_config_dir()?;
        Self::open_at(config_root.join(PREFERENCES_FILE_NAME))
    }

    fn open_at(path: PathBuf) -> Result<Self> {
        let parent = path.parent().ok_or(CaptureError::StorageUnavailable)?;
        ensure_private_directory(parent)?;
        let preferences = match read_preferences(&path)? {
            Some(preferences) => preferences,
            None => {
                let preferences = Preferences::default();
                write_preferences(&path, &preferences)?;
                preferences
            }
        };
        preferences.validate()?;
        Ok(Self {
            path,
            preferences,
            panel_markup_open: false,
            markup_size: None,
        })
    }

    pub fn get(&self) -> Preferences {
        self.preferences.clone()
    }

    pub fn update(&mut self, update: PreferencesUpdate) -> Result<Preferences> {
        let mut next = self.preferences.clone();
        next.apply_update(update)?;
        next.validate()?;
        write_preferences(&self.path, &next)?;
        self.preferences = next.clone();
        Ok(next)
    }

    /// Markup temporarily enlarges the panel; its size is not the remembered
    /// composing size until markup ends.
    pub fn set_panel_markup(&mut self, size: Option<(f64, f64)>) {
        self.panel_markup_open = size.is_some();
        self.markup_size = size.or(self.markup_size);
    }

    /// Whether this is the size markup set, give or take a rounded pixel.
    pub fn is_markup_size(&self, width: f64, height: f64) -> bool {
        self.markup_size
            .is_some_and(|(markup_width, markup_height)| {
                (markup_width - width).abs() <= 1.0 && (markup_height - height).abs() <= 1.0
            })
    }

    pub fn remember_expanded_size(&mut self, width: f64, height: f64) -> Result<()> {
        if !self.preferences.remember_expanded_size || self.panel_markup_open {
            return Ok(());
        }
        let mut next = self.preferences.clone();
        next.set_expanded_size(width, height)?;
        write_preferences(&self.path, &next)?;
        self.preferences = next;
        Ok(())
    }
}

fn valid_width(value: f64) -> bool {
    value.is_finite() && (EXPANDED_MIN_WIDTH..=EXPANDED_MAX_WIDTH).contains(&value)
}

fn valid_height(value: f64) -> bool {
    value.is_finite() && (EXPANDED_MIN_HEIGHT..=EXPANDED_MAX_HEIGHT).contains(&value)
}

fn read_preferences(path: &Path) -> Result<Option<Preferences>> {
    let metadata = match fs::symlink_metadata(path) {
        Ok(metadata) => metadata,
        Err(error) if error.kind() == std::io::ErrorKind::NotFound => return Ok(None),
        Err(_) => return Err(CaptureError::StorageUnavailable),
    };
    if metadata.file_type().is_symlink()
        || !metadata.is_file()
        || metadata.len() > MAX_PREFERENCES_BYTES
    {
        return Err(CaptureError::StorageUnavailable);
    }
    verify_private_owner_and_mode(&metadata)?;

    let mut file = open_private_readonly(path)?;
    let mut bytes = Vec::with_capacity(usize::try_from(metadata.len()).unwrap_or(0));
    file.read_to_end(&mut bytes)
        .map_err(|_| CaptureError::StorageUnavailable)?;
    let preferences: Preferences =
        serde_json::from_slice(&bytes).map_err(|_| CaptureError::StorageUnavailable)?;
    preferences.validate()?;
    Ok(Some(preferences))
}

fn write_preferences(path: &Path, preferences: &Preferences) -> Result<()> {
    preferences.validate()?;
    let parent = path.parent().ok_or(CaptureError::StorageUnavailable)?;
    ensure_private_directory(parent)?;
    match fs::symlink_metadata(path) {
        Ok(metadata) if metadata.file_type().is_symlink() || !metadata.is_file() => {
            return Err(CaptureError::StorageUnavailable);
        }
        Ok(metadata) => verify_private_owner_and_mode(&metadata)?,
        Err(error) if error.kind() == std::io::ErrorKind::NotFound => {}
        Err(_) => return Err(CaptureError::StorageUnavailable),
    }

    let bytes = serde_json::to_vec(preferences).map_err(|_| CaptureError::StorageUnavailable)?;
    if bytes.len() > usize::try_from(MAX_PREFERENCES_BYTES).expect("constant fits usize") {
        return Err(CaptureError::StorageUnavailable);
    }
    let temporary = parent.join(format!(".preferences-{}.tmp", uuid::Uuid::now_v7()));
    let mut file = open_private_new_file(&temporary)?;
    let result = (|| {
        file.write_all(&bytes)
            .map_err(|_| CaptureError::StorageUnavailable)?;
        file.sync_all()
            .map_err(|_| CaptureError::StorageUnavailable)?;
        fs::rename(&temporary, path).map_err(|_| CaptureError::StorageUnavailable)?;
        sync_directory(parent)
    })();
    drop(file);
    if result.is_err() {
        let _ = fs::remove_file(&temporary);
    }
    result
}

fn ensure_private_directory(path: &Path) -> Result<()> {
    reject_symlink_components(path)?;
    fs::create_dir_all(path).map_err(|_| CaptureError::StorageUnavailable)?;
    reject_symlink_components(path)?;
    let metadata = fs::symlink_metadata(path).map_err(|_| CaptureError::StorageUnavailable)?;
    if metadata.file_type().is_symlink() || !metadata.is_dir() {
        return Err(CaptureError::StorageUnavailable);
    }
    verify_owner(&metadata)?;
    #[cfg(unix)]
    {
        use std::os::unix::fs::PermissionsExt;
        fs::set_permissions(path, fs::Permissions::from_mode(0o700))
            .map_err(|_| CaptureError::StorageUnavailable)?;
        let metadata = fs::metadata(path).map_err(|_| CaptureError::StorageUnavailable)?;
        verify_private_owner_and_mode(&metadata)?;
    }
    Ok(())
}

fn reject_symlink_components(path: &Path) -> Result<()> {
    if !path.is_absolute() {
        return Err(CaptureError::StorageUnavailable);
    }
    let mut current = PathBuf::new();
    for component in path.components() {
        current.push(component.as_os_str());
        match fs::symlink_metadata(&current) {
            Ok(metadata) => {
                if metadata.file_type().is_symlink() || (current != path && !metadata.is_dir()) {
                    return Err(CaptureError::StorageUnavailable);
                }
            }
            Err(error) if error.kind() == std::io::ErrorKind::NotFound => break,
            Err(_) => return Err(CaptureError::StorageUnavailable),
        }
    }
    Ok(())
}

fn verify_private_owner_and_mode(metadata: &fs::Metadata) -> Result<()> {
    verify_owner(metadata)?;
    #[cfg(unix)]
    {
        use std::os::unix::fs::MetadataExt;
        if metadata.mode() & 0o077 != 0 {
            return Err(CaptureError::StorageUnavailable);
        }
    }
    #[cfg(not(unix))]
    let _ = metadata;
    Ok(())
}

fn verify_owner(metadata: &fs::Metadata) -> Result<()> {
    #[cfg(unix)]
    {
        use std::os::unix::fs::MetadataExt;
        if metadata.uid() != rustix::process::getuid().as_raw() {
            return Err(CaptureError::StorageUnavailable);
        }
    }
    #[cfg(not(unix))]
    let _ = metadata;
    Ok(())
}

fn open_private_new_file(path: &Path) -> Result<File> {
    let mut options = OpenOptions::new();
    options.write(true).create_new(true);
    #[cfg(unix)]
    {
        use std::os::unix::fs::OpenOptionsExt;
        options.mode(0o600).custom_flags(
            i32::try_from(rustix::fs::OFlags::NOFOLLOW.bits()).expect("O_NOFOLLOW fits i32"),
        );
    }
    options
        .open(path)
        .map_err(|_| CaptureError::StorageUnavailable)
}

fn open_private_readonly(path: &Path) -> Result<File> {
    let mut options = OpenOptions::new();
    options.read(true);
    #[cfg(unix)]
    {
        use std::os::unix::fs::OpenOptionsExt;
        options.custom_flags(
            i32::try_from(rustix::fs::OFlags::NOFOLLOW.bits()).expect("O_NOFOLLOW fits i32"),
        );
    }
    options
        .open(path)
        .map_err(|_| CaptureError::StorageUnavailable)
}

fn sync_directory(path: &Path) -> Result<()> {
    #[cfg(unix)]
    File::open(path)
        .and_then(|directory| directory.sync_all())
        .map_err(|_| CaptureError::StorageUnavailable)?;
    #[cfg(not(unix))]
    let _ = path;
    Ok(())
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn defaults_are_versioned_and_bounded() {
        let preferences = Preferences::default();
        preferences.validate().expect("defaults are valid");
        assert!(preferences.always_on_top);
        assert!(!preferences.start_hidden_when_autostarted);
        assert!(preferences.remember_expanded_size);
    }

    #[test]
    fn writes_are_durable_and_reject_schema_drift() {
        let directory = tempfile::tempdir().expect("tempdir");
        let path = directory.path().join("preferences.json");
        let mut store = PreferencesStore::open_at(path.clone()).expect("create preferences");
        store
            .update(PreferencesUpdate {
                always_on_top: Some(false),
                ..Default::default()
            })
            .expect("update preferences");
        assert!(
            !PreferencesStore::open_at(path.clone())
                .expect("reload preferences")
                .get()
                .always_on_top
        );
        fs::write(&path, br#"{"version":1,"alwaysOnTop":true,"startHiddenWhenAutostarted":true,"rememberExpandedSize":true,"expandedWidth":352,"expandedHeight":252,"unexpected":true}"#)
            .expect("write corrupt fixture");
        assert!(PreferencesStore::open_at(path).is_err());
    }

    #[cfg(unix)]
    #[test]
    fn symlinked_preferences_are_rejected() {
        use std::os::unix::fs::symlink;

        let directory = tempfile::tempdir().expect("tempdir");
        let target = directory.path().join("target.json");
        fs::write(&target, b"{}").expect("target");
        let path = directory.path().join("preferences.json");
        symlink(&target, &path).expect("symlink");
        assert!(PreferencesStore::open_at(path).is_err());
    }

    #[cfg(unix)]
    #[test]
    fn symlinked_preference_directory_component_is_rejected() {
        use std::os::unix::fs::symlink;

        let directory = tempfile::tempdir().expect("tempdir");
        let real = directory.path().join("real");
        fs::create_dir(&real).expect("real directory");
        let linked = directory.path().join("linked");
        symlink(&real, &linked).expect("directory symlink");
        assert!(PreferencesStore::open_at(linked.join("preferences.json")).is_err());
    }

    #[test]
    fn a_chosen_name_wins_over_the_systems_and_a_generic_one_is_left_out() {
        assert_eq!(super::computer_name("study\n").as_deref(), Some("study"));
        assert_eq!(
            super::computer_name("study.home.arpa").as_deref(),
            Some("study")
        );
        for generic in ["", "\n", "localhost", "Localhost.localdomain\n"] {
            assert_eq!(super::computer_name(generic), None, "{generic:?}");
        }
        let chosen = super::Preferences {
            client_name: Some("Kitchen laptop".into()),
            ..Default::default()
        };
        assert_eq!(
            chosen.effective_client_name().as_deref(),
            Some("Kitchen laptop")
        );
    }

    #[test]
    fn client_name_is_optional_bounded_cleared_by_empty_and_persisted() {
        let directory = tempfile::tempdir().expect("tempdir");
        let path = directory.path().join("preferences.json");
        let mut store = PreferencesStore::open_at(path.clone()).expect("create preferences");
        assert_eq!(store.get().client_name, None);
        let updated = store
            .update(PreferencesUpdate {
                client_name: Some("Synthetic laptop".into()),
                ..Default::default()
            })
            .expect("set client name");
        assert_eq!(updated.client_name.as_deref(), Some("Synthetic laptop"));
        assert_eq!(
            PreferencesStore::open_at(path.clone())
                .expect("reload")
                .get()
                .client_name
                .as_deref(),
            Some("Synthetic laptop")
        );
        for invalid in [
            "é".repeat(65),
            String::from("name\0hidden"),
            String::from("two\nlines"),
        ] {
            assert!(matches!(
                store.update(PreferencesUpdate {
                    client_name: Some(invalid),
                    ..Default::default()
                }),
                Err(CaptureError::InvalidClientName)
            ));
            assert_eq!(store.get().client_name.as_deref(), Some("Synthetic laptop"));
        }
        assert_eq!(
            store
                .update(PreferencesUpdate {
                    client_name: Some(String::new()),
                    ..Default::default()
                })
                .expect("clear client name")
                .client_name,
            None
        );
        let stored = fs::read_to_string(&path).expect("stored preferences");
        assert!(!stored.contains("clientName"));
        assert_eq!(
            PreferencesStore::open_at(path)
                .expect("reload cleared")
                .get()
                .client_name,
            None
        );
    }

    #[test]
    fn markup_keeps_the_remembered_size_through_close_hide_and_quit() {
        let directory = tempfile::tempdir().expect("tempdir");
        let path = directory.path().join("preferences.json");
        let mut store = PreferencesStore::open_at(path.clone()).expect("create preferences");
        store
            .remember_expanded_size(440.0, 500.0)
            .expect("remember composing size");
        store.set_panel_markup(Some((1132.0, 794.0)));
        assert!(store.is_markup_size(1132.4, 793.6));
        assert!(!store.is_markup_size(440.0, 500.0));
        // A close, a hide for a screenshot and a quit all pass the visible
        // widget through this entry point while markup is open.
        for (width, height) in [(1400.0, 900.0), (1300.0, 860.0), (1500.0, 950.0)] {
            store
                .remember_expanded_size(width, height)
                .expect("markup size ignored");
            assert_eq!(
                (store.get().expanded_width, store.get().expanded_height),
                (440.0, 500.0)
            );
        }
        let reloaded = PreferencesStore::open_at(path)
            .expect("reload preferences")
            .get();
        assert_eq!(
            (reloaded.expanded_width, reloaded.expanded_height),
            (440.0, 500.0)
        );
        store.set_panel_markup(None);
        // Closed and opened again, the window may still report the large size.
        assert!(store.is_markup_size(1132.0, 794.0));
        store
            .remember_expanded_size(460.0, 520.0)
            .expect("remember ordinary resize after markup");
        assert_eq!(
            (store.get().expanded_width, store.get().expanded_height),
            (460.0, 520.0)
        );
    }

    #[test]
    fn old_preferences_shape_starts_and_a_stored_bad_name_fails_closed() {
        let defaults = Preferences::default();
        let json = serde_json::to_value(&defaults).expect("serialize defaults");
        assert!(json.get("clientName").is_none());
        assert_eq!(json["version"], 1);
        let legacy = br#"{"version":1,"alwaysOnTop":true,"startHiddenWhenAutostarted":false,"rememberExpandedSize":true,"expandedWidth":380.0,"expandedHeight":420.0}"#;
        let parsed: Preferences = serde_json::from_slice(legacy).expect("legacy file reads");
        assert_eq!(parsed, defaults);
        // An older 0.2.0 Preferences document denies unknown fields; prove it
        // refuses a file carrying the new field so rollback behaviour is explicit.
        #[allow(dead_code)]
        #[derive(serde::Deserialize)]
        #[serde(rename_all = "camelCase", deny_unknown_fields)]
        struct LegacyPreferences {
            version: u8,
            always_on_top: bool,
            start_hidden_when_autostarted: bool,
            remember_expanded_size: bool,
            expanded_width: f64,
            expanded_height: f64,
        }
        let mut with_name = serde_json::to_value(&defaults).unwrap();
        with_name["clientName"] = "Synthetic laptop".into();
        assert!(serde_json::from_value::<LegacyPreferences>(with_name).is_err());

        // Only the name differs, so only the name can be what is refused.
        let directory = tempfile::tempdir().expect("tempdir");
        let path = directory.path().join("preferences.json");
        drop(PreferencesStore::open_at(path.clone()).expect("a private file"));
        for (name, accepted) in [("Study laptop", true), ("line\nbreak", false)] {
            let mut document = serde_json::to_value(&defaults).unwrap();
            document["clientName"] = name.into();
            fs::write(&path, document.to_string()).expect("write preferences");
            assert_eq!(PreferencesStore::open_at(path.clone()).is_ok(), accepted);
        }
    }
}
