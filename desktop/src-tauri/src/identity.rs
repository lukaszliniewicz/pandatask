//! Desktop identity constants generated from `desktop/identity.json` by
//! `build.rs` (see `desktop/IDENTITY.md`). Edit that file, then run
//! `node scripts/sync-identity.mjs` for the non-Rust copies; never edit the
//! generated values here.
include!(concat!(env!("OUT_DIR"), "/pandatask-identity.rs"));

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn derived_keyring_services_extend_the_keyring_service() {
        assert_eq!(
            DELIVERY_KEYRING_SERVICE,
            format!("{KEYRING_SERVICE}.delivery.v1")
        );
        assert_eq!(
            CREDENTIAL_KEYRING_SERVICE,
            format!("{KEYRING_SERVICE}.credentials.v1")
        );
        assert_eq!(
            SCREENCAST_KEYRING_SERVICE,
            format!("{KEYRING_SERVICE}.screencast.v1")
        );
        assert!(!APP_ID.is_empty() && !PRODUCT_NAME.is_empty() && !NPM_PACKAGE_NAME.is_empty());
        assert!(!DBUS_SOURCE_INTERFACE.is_empty());
    }
}
