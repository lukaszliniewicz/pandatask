//! No update authority is inherited from Carlina. Enable updates only after a
//! separately reviewed Pandatask Capture signing key and endpoint are published.
use crate::{
    commands::{ReleaseStatus, UpdateCheck},
    error::{CaptureError, Result},
};

pub fn status() -> Result<ReleaseStatus> {
    Ok(ReleaseStatus {
        managed: false,
        running_version: env!("CARGO_PKG_VERSION").to_owned(),
        current_version: None,
        previous_version: None,
        rollback_available: false,
        last_operation: None,
    })
}
pub fn check_update() -> Result<UpdateCheck> {
    Err(CaptureError::StorageUnavailable)
}
pub fn spawn_apply(_fingerprint: &str) -> Result<()> {
    Err(CaptureError::StorageUnavailable)
}
pub fn spawn_rollback() -> Result<()> {
    Err(CaptureError::StorageUnavailable)
}
