#![cfg_attr(not(debug_assertions), windows_subsystem = "windows")]

fn main() {
    #[cfg(target_os = "linux")]
    if let Err(error) = linux_startup::prepare() {
        eprintln!("{error}");
        std::process::exit(2);
    }
    pandatask_capture::run();
}

#[cfg(target_os = "linux")]
mod linux_startup {
    use std::{ffi::OsStr, path::Path};

    const INVALID_BACKEND: &str =
        "Capture backend must be auto, wayland or x11 (PANDATASK_CAPTURE_GDK_BACKEND).";

    fn own_appimage(appimage: bool, appdir: Option<&Path>, executable: Option<&Path>) -> bool {
        appimage
            && matches!((appdir, executable), (Some(dir), Some(exe)) if dir.is_absolute() && exe.starts_with(dir))
    }

    fn backend(
        requested: Option<&OsStr>,
        appimage: bool,
        wayland: bool,
        kde: bool,
    ) -> Result<Option<&'static str>, &'static str> {
        match requested.map(OsStr::to_str) {
            Some(Some("wayland")) => Ok(Some("wayland")),
            Some(Some("x11")) => Ok(Some("x11")),
            Some(Some("auto")) => Ok(Some(if wayland { "wayland,x11" } else { "x11" })),
            Some(_) => Err(INVALID_BACKEND),
            // linuxdeploy's GTK hook overwrites GDK_BACKEND with x11. Restore
            // native session selection inside the executable, before GTK starts.
            None if appimage && wayland && kde => Ok(Some("wayland,x11")),
            None => Ok(None),
        }
    }

    pub(super) fn prepare() -> Result<(), &'static str> {
        let requested = std::env::var_os("PANDATASK_CAPTURE_GDK_BACKEND");
        let appdir = std::env::var_os("APPDIR");
        let executable = std::env::current_exe().ok();
        let appimage = own_appimage(
            std::env::var_os("APPIMAGE").is_some(),
            appdir.as_deref().map(Path::new),
            executable.as_deref(),
        );
        let wayland = std::env::var("XDG_SESSION_TYPE").as_deref() == Ok("wayland")
            || std::env::var_os("WAYLAND_DISPLAY").is_some_and(|v| !v.is_empty());
        let kde = std::env::var("XDG_CURRENT_DESKTOP")
            .unwrap_or_default()
            .split(':')
            .any(|part| part.eq_ignore_ascii_case("KDE"));
        let selected = backend(requested.as_deref(), appimage, wayland, kde)?;
        // SAFETY: this is the first operation in main, before GTK, Tauri,
        // async runtimes or any application threads have been initialized.
        unsafe {
            if let Some(selected) = selected {
                std::env::set_var("GDK_BACKEND", selected);
            }
            // A terminal/editor launch must not borrow its parent's taskbar
            // identity. GTK advertises Capture's own canonical ID below.
            for key in [
                "BAMF_DESKTOP_FILE_HINT",
                "GIO_LAUNCHED_DESKTOP_FILE",
                "GIO_LAUNCHED_DESKTOP_FILE_PID",
                "CHROME_DESKTOP",
            ] {
                std::env::remove_var(key);
            }
        }
        Ok(())
    }

    #[cfg(test)]
    mod tests {
        use super::*;

        #[test]
        fn parent_appimage_environment_cannot_override_direct_capture_launch() {
            let capture = Path::new("/tmp/capture.AppDir/usr/bin/pandatask-capture");
            assert!(own_appimage(
                true,
                Some(Path::new("/tmp/capture.AppDir")),
                Some(capture)
            ));
            assert!(!own_appimage(
                true,
                Some(Path::new("/tmp/codex.AppDir")),
                Some(capture)
            ));
            assert!(!own_appimage(
                true,
                Some(Path::new("/tmp/capture.AppDir-other")),
                Some(capture)
            ));
            assert!(!own_appimage(true, Some(Path::new("")), Some(capture)));
            assert!(!own_appimage(
                false,
                Some(Path::new("/tmp/capture.AppDir")),
                Some(capture)
            ));
            assert!(!own_appimage(true, None, Some(capture)));
            assert!(!own_appimage(
                true,
                Some(Path::new("/tmp/capture.AppDir")),
                None
            ));
        }

        #[test]
        fn appimage_follows_wayland_session_but_direct_launch_keeps_gdk_choice() {
            assert_eq!(backend(None, true, true, true), Ok(Some("wayland,x11")));
            assert_eq!(backend(None, true, true, false), Ok(None));
            assert_eq!(backend(None, true, false, true), Ok(None));
            assert_eq!(backend(None, false, true, true), Ok(None));
            assert_eq!(backend(None, false, false, true), Ok(None));
        }

        #[test]
        fn explicit_backend_override_supports_compatibility_and_rejects_unknown_values() {
            for appimage in [true, false] {
                for wayland in [true, false] {
                    assert_eq!(
                        backend(Some(OsStr::new("x11")), appimage, wayland, true),
                        Ok(Some("x11"))
                    );
                    assert_eq!(
                        backend(Some(OsStr::new("wayland")), appimage, wayland, true),
                        Ok(Some("wayland"))
                    );
                    assert_eq!(
                        backend(Some(OsStr::new("auto")), appimage, wayland, true),
                        Ok(Some(if wayland { "wayland,x11" } else { "x11" }))
                    );
                    assert_eq!(
                        backend(Some(OsStr::new("unknown")), appimage, wayland, true),
                        Err(INVALID_BACKEND)
                    );
                    assert_eq!(
                        backend(Some(OsStr::new("")), appimage, wayland, true),
                        Err(INVALID_BACKEND)
                    );
                }
            }
        }
    }
}
