//! KDE consumes AltGr/Shift when Polish Space resolves to nobreakspace. Add a
//! secondary sequence to the existing portal-owned action, without taking its
//! ownership, changing the keyboard map or replacing a user's custom shortcut.
use std::{path::PathBuf, time::Duration};

const COMPONENT: &str = crate::identity::APP_ID;
const DEFAULT_SELECTION: i32 = 0x0e00_0020; // Ctrl + Alt + Shift + Space
const POLISH_ALTGR_SELECTION: i32 = 0x0400_00a0; // Ctrl + nobreakspace
const MAX_SEQUENCES: usize = 8;

type Sequence = (Vec<i32>,);

fn polish_layout(config: &str) -> bool {
    let mut layout_section = false;
    config.lines().any(|line| {
        let line = line.trim();
        if line.starts_with('[') {
            layout_section = line == "[Layout]";
            false
        } else {
            layout_section && line.strip_prefix("LayoutList=").is_some_and(|v| v == "pl")
        }
    })
}

fn enabled() -> bool {
    if !std::env::var("XDG_CURRENT_DESKTOP")
        .unwrap_or_default()
        .split(':')
        .any(|v| v.eq_ignore_ascii_case("KDE"))
    {
        return false;
    }
    let Some(root) = std::env::var_os("XDG_CONFIG_HOME")
        .map(PathBuf::from)
        .filter(|p| p.is_absolute())
        .or_else(dirs::config_dir)
    else {
        return false;
    };
    let file = root.join("kxkbrc");
    std::fs::metadata(&file).is_ok_and(|m| m.len() <= 16 * 1024)
        && std::fs::read_to_string(file).is_ok_and(|c| polish_layout(&c))
}

fn has(sequences: &[Sequence], key: i32) -> bool {
    sequences
        .iter()
        .any(|(v,)| v.first() == Some(&key) && v.iter().skip(1).all(|i| *i == 0))
}

fn eligible(sequences: &[Sequence]) -> bool {
    sequences.len() <= MAX_SEQUENCES
        && sequences.iter().all(|(v,)| v.len() <= 4)
        && has(sequences, DEFAULT_SELECTION)
}

/// Failure is optional and silent. The approved portal bindings remain usable.
pub(crate) async fn ensure() -> bool {
    if !enabled() {
        return false;
    }
    ensure_inner().await.unwrap_or(false)
}

async fn ensure_inner() -> Result<bool, zbus::Error> {
    let connection = zbus::connection::Builder::session()?
        .method_timeout(Duration::from_millis(250))
        .build()
        .await?;
    let proxy = zbus::Proxy::new(
        &connection,
        "org.kde.kglobalaccel",
        "/kglobalaccel",
        "org.kde.KGlobalAccel",
    )
    .await?;
    // Four fields are required by KGlobalAccel's action identity. The foreign
    // setter is the settings API: setShortcutKeys would steal portal ownership.
    let action = [
        COMPONENT,
        "capture-selection",
        crate::identity::PRODUCT_NAME,
        "Review selected text in Pandatask",
    ];
    let sequences: Vec<Sequence> = proxy.call("shortcutKeys", &action.as_slice()).await?;
    if !eligible(&sequences) {
        return Ok(false);
    }
    if has(&sequences, POLISH_ALTGR_SELECTION) {
        return Ok(true);
    }
    if sequences.len() == MAX_SEQUENCES {
        return Ok(false);
    }
    let available: bool = proxy
        .call(
            "isGlobalShortcutAvailable",
            &(POLISH_ALTGR_SELECTION, COMPONENT),
        )
        .await?;
    if !available {
        return Ok(false);
    }
    let mut updated = sequences;
    updated.push((vec![POLISH_ALTGR_SELECTION, 0, 0, 0],));
    let _: () = proxy
        .call("setForeignShortcutKeys", &(action.as_slice(), updated))
        .await?;
    let verified: Vec<Sequence> = proxy.call("shortcutKeys", &action.as_slice()).await?;
    Ok(eligible(&verified) && has(&verified, POLISH_ALTGR_SELECTION))
}

#[cfg(test)]
mod tests {
    use super::*;
    #[test]
    fn alias_is_limited_to_the_polish_layout_and_default_action() {
        assert!(polish_layout("[Layout]\nLayoutList=pl\nUse=true"));
        assert!(!polish_layout("[Layout]\nLayoutList=us,pl"));
        assert!(!polish_layout("[Other]\nLayoutList=pl"));
        assert!(eligible(&[(vec![DEFAULT_SELECTION, 0, 0, 0],)]));
        assert!(!eligible(&[]));
        assert!(!eligible(&[(vec![1234],)]));
        assert!(!eligible(&[(vec![DEFAULT_SELECTION, 1234],)]));
    }
}
