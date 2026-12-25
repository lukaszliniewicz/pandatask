// desktop/identity.json is the canonical desktop identity (see
// desktop/IDENTITY.md). Generating the constants here keeps the Rust side
// on that one source with no extra build dependency: the file is a flat
// JSON object of string fields, verified field by field below.
fn identity_field(json: &str, key: &str) -> String {
    let quoted_key = format!("\"{key}\"");
    let Some(key_at) = json.find(&quoted_key) else {
        panic!("desktop/identity.json must define {key} (see desktop/IDENTITY.md)");
    };
    let rest = &json[key_at + quoted_key.len()..];
    let Some(colon) = rest.find(':') else {
        panic!("desktop/identity.json field {key} has no value");
    };
    let rest = rest[colon + 1..].trim_start();
    let Some(rest) = rest.strip_prefix('"') else {
        panic!("desktop/identity.json field {key} must be a string");
    };
    let mut value = String::new();
    let mut chars = rest.chars();
    loop {
        match chars.next() {
            Some('"') => break,
            Some('\\') => {
                let escaped = chars.next().expect("unterminated escape in identity.json");
                value.push(match escaped {
                    'n' => '\n',
                    't' => '\t',
                    'r' => '\r',
                    other => other,
                });
            }
            Some(other) => value.push(other),
            None => panic!("desktop/identity.json field {key} is not terminated"),
        }
    }
    if value.is_empty() {
        panic!("desktop/identity.json field {key} must not be empty");
    }
    value
}

fn check_identity_chars(field: &str, value: &str, allow_hyphen: bool, extra: &[char]) {
    // A hyphen is invalid in a D-Bus interface name (and in the object path
    // derived from it), so dbusSourceInterface passes allow_hyphen = false,
    // matching the validator in scripts/sync-identity.mjs.
    let valid = value.bytes().all(|byte| {
        byte.is_ascii_alphanumeric()
            || (allow_hyphen && byte == b'-')
            || byte == b'.'
            || extra.contains(&(byte as char))
    });
    assert!(
        valid && !value.starts_with('.') && !value.ends_with('.') && !value.contains(".."),
        "desktop/identity.json field {field} has unsafe characters: {value:?}"
    );
}

fn generate_identity_constants() {
    let manifest_dir =
        std::path::PathBuf::from(std::env::var("CARGO_MANIFEST_DIR").expect("manifest dir"));
    let identity_path = manifest_dir.join("..").join("identity.json");
    println!("cargo:rerun-if-changed={}", identity_path.display());
    let json = std::fs::read_to_string(&identity_path)
        .expect("desktop/identity.json must exist (see desktop/IDENTITY.md)");
    let app_id = identity_field(&json, "appId");
    let product_name = identity_field(&json, "productName");
    let npm_package_name = identity_field(&json, "npmPackageName");
    let keyring_service = identity_field(&json, "keyringService");
    let dbus_source_interface = identity_field(&json, "dbusSourceInterface");
    check_identity_chars("appId", &app_id, true, &[]);
    check_identity_chars("keyringService", &keyring_service, true, &[]);
    check_identity_chars("dbusSourceInterface", &dbus_source_interface, false, &[]);
    check_identity_chars("npmPackageName", &npm_package_name, true, &['@', '/', '_']);
    assert!(
        !product_name.contains(['"', '\\', '\n', '\r']),
        "desktop/identity.json productName must not contain quotes or newlines"
    );
    let out_dir = std::path::PathBuf::from(std::env::var("OUT_DIR").expect("OUT_DIR"));
    let delivery = format!("{keyring_service}.delivery.v1");
    let credentials = format!("{keyring_service}.credentials.v1");
    let screencast = format!("{keyring_service}.screencast.v1");
    let generated = format!(
        "pub const APP_ID: &str = {app_id:?};\n\
         pub const PRODUCT_NAME: &str = {product_name:?};\n\
         pub const NPM_PACKAGE_NAME: &str = {npm_package_name:?};\n\
         pub const KEYRING_SERVICE: &str = {keyring_service:?};\n\
         pub const DELIVERY_KEYRING_SERVICE: &str = {delivery:?};\n\
         pub const CREDENTIAL_KEYRING_SERVICE: &str = {credentials:?};\n\
         pub const SCREENCAST_KEYRING_SERVICE: &str = {screencast:?};\n\
         pub const DBUS_SOURCE_INTERFACE: &str = {dbus_source_interface:?};\n"
    );
    std::fs::write(out_dir.join("pandatask-identity.rs"), generated)
        .expect("write generated identity constants");
}

fn main() {
    generate_identity_constants();
    println!("cargo:rerun-if-env-changed=CARGO_FEATURE_DESKTOP");
    if std::env::var_os("CARGO_FEATURE_DESKTOP").is_some() {
        let attributes = tauri_build::Attributes::new().app_manifest(
            tauri_build::AppManifest::new().commands(&[
                "get_shortcut_status",
                "retry_shortcuts",
                "cancel_shortcuts",
                "configure_shortcuts",
                "load_ordinary_draft",
                "update_ordinary_draft",
                "commit_ordinary_draft",
                "read_draft_screenshot",
                "replace_draft_screenshot",
                "complete_exit",
                "save_text_capture",
                "capture_selection_for_note",
                "save_passage",
                "release_passage",
                "undo_passage",
                "move_passage_to_draft",
                "forget_selection_source",
                "list_capture_receipts",
                "list_capture_summaries",
                "list_pending_append_intents",
                "acknowledge_append_intent",
                "get_capture",
                "delete_capture",
                "export_recovery",
                "import_recovery",
                "show_capture_window",
                "hide_capture_window",
                "consume_quick_capture_request",
                "start_widget_drag",
                "set_panel_open",
                "set_panel_markup",
                "set_toolbar_menu",
                "set_toolbar_reach",
                "request_panel_action",
                "publish_toolbar_state",
                "get_toolbar_state",
                "get_capture_preferences",
                "update_capture_preferences",
                "get_release_status",
                "check_for_release_update",
                "apply_release_update",
                "rollback_release",
                "connect_pandatask",
                "select_capture_profile",
                "list_capture_destinations",
                "assign_capture_profile",
                "get_capture_storage_status",
                "create_screenshot_upload_copy",
                "remove_accepted_local_capture",
                "open_capture_note",
                "get_delivery_status",
                "retry_delivery",
                "start_audio_capture",
                "stop_audio_capture",
                "cancel_audio_capture",
                "get_audio_recording_status",
                "take_screenshot",
                "attach_screenshot_to_draft",
                "paste_image_into_draft",
                "remove_draft_screenshot",
                "discard_ordinary_draft",
                "take_screenshot_with_annotation",
                "save_annotation_text",
                "update_annotation_draft",
                "list_pending_annotation_intents",
                "discard_annotation_intent",
                "stop_audio_capture_for_annotation",
            ]),
        );
        tauri_build::try_build(attributes).expect("failed to build Capture's Tauri ACL");
    }
}
