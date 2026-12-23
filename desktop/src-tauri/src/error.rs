use thiserror::Error;

/// Errors returned through the webview boundary intentionally omit operating-system,
/// database, and credential-store detail. Those details can include private paths or
/// backend messages and do not help someone recover a capture from the UI.
#[derive(Debug, Error, PartialEq, Eq)]
pub enum CaptureError {
    #[error("This draft changed before the operation completed. The newer draft is kept.")]
    DraftConflict,
    #[error("Write a thought before saving.")]
    EmptyCapture,
    #[error("That capture is too large to save locally.")]
    CaptureTooLarge,
    #[error("That capture ID is invalid.")]
    InvalidCaptureId,
    #[error("The requested receipt limit is invalid.")]
    InvalidReceiptLimit,
    #[error("The protected local key is unavailable. Capture did not save this capture.")]
    KeyUnavailable,
    #[error(
        "The protected local key is missing. Existing files are unchanged. Start with --recovery-profile UUID to restore a backup into a separate vault."
    )]
    ExistingSpoolKeyMissing,
    #[error(
        "The protected local key does not match. Existing files are unchanged. Start with --recovery-profile UUID to restore a backup into a separate vault."
    )]
    ExistingSpoolKeyMismatch,
    #[error(
        "An existing empty legacy spool cannot be authenticated safely. Capture did not change it. Recover it from a known-good backup or reinitialize it only if it contains no needed captures."
    )]
    ExistingEmptyLegacySpool,
    #[error(
        "The protected local key changed during initialization. Capture did not create a spool."
    )]
    KeyInitializationConflict,
    #[error("The protected local key is invalid. Capture did not save this capture.")]
    InvalidKey,
    #[error("The capture could not be read safely.")]
    UnreadableCapture,
    #[error("The capture was not found.")]
    CaptureNotFound,
    #[error("Capture is already recording audio. Stop or cancel that recording first.")]
    AudioRecordingInProgress,
    #[error("Capture is not recording audio.")]
    AudioRecordingNotActive,
    #[error("Capture could not start the default microphone. No audio was saved.")]
    AudioInputUnavailable,
    #[error(
        "Capture could not finalize the recording safely. Keep the window open to retry or recover protected audio."
    )]
    AudioCaptureFailed,
    #[error("Capture could not write protected audio. Keep the window open and retry.")]
    AudioStorageFailed,
    #[error("Capture did not receive any audio to save.")]
    AudioCaptureEmpty,
    #[error(
        "Capture could not start area selection. Check the screen-sharing permission and display setup, then try again. No screenshot was saved."
    )]
    ScreenshotUnavailable,
    #[error("The selected screenshot could not be saved safely.")]
    ScreenshotCaptureFailed,
    #[error("That capture is being delivered. Try deleting it again shortly.")]
    CaptureDeliveryInProgress,
    #[error("This screenshot has a saved annotation. Delete the annotation first.")]
    CaptureHasRelatedAnnotation,
    #[error("The browser selection request is invalid.")]
    InvalidBrowserCapture,
    #[error("Enter a title of up to 255 characters on one line.")]
    InvalidCaptureTitle,
    #[error("Enter a computer name of up to 64 characters on one line.")]
    InvalidClientName,
    #[error("Add a title or some text to save this as a task.")]
    TaskNameRequired,
    #[error("The captured source observation is invalid.")]
    InvalidSourceObservation,
    #[error("Capture could not read copied text. Nothing was saved.")]
    ClipboardUnavailable,
    #[error("There is no copied text to save.")]
    ClipboardEmpty,
    #[error("The copied item is not text. Nothing was saved.")]
    ClipboardNonText,
    #[error("That request ID already committed a different capture.")]
    IdempotencyCollision,
    #[error("Choose a non-empty recovery password of at most 1024 UTF-8 bytes.")]
    InvalidRecoveryPassphrase,
    #[error(
        "That recovery export is invalid or the password is incorrect. Capture did not import anything."
    )]
    InvalidRecoveryArchive,
    #[error("Capture could not publish the recovery export.")]
    RecoveryPublicationFailed,
    #[error("Capture could not complete recovery safely.")]
    RecoveryUnavailable,
    #[error("That server address is not safe for Capture pairing.")]
    InvalidDeliveryBaseUrl,
    #[error("Capture pairing was cancelled. Existing pairing was kept.")]
    PairingCancelled,
    #[error("Capture is already waiting for a pairing result.")]
    PairingInProgress,
    #[error("Capture could not complete pairing. Existing pairing was kept.")]
    PairingFailed,
    #[error("Capture could not receive the pairing result safely.")]
    InvalidPairingCallback,
    #[error("Capture could not open the system browser for pairing.")]
    BrowserLaunchFailed,
    #[error(
        "Capture could not store the rotated delivery credential. Delivery is paused to protect your captures."
    )]
    DeliveryCredentialUnavailable,
    #[error("Capture delivery is unavailable right now. Your captures remain safely queued.")]
    DeliveryUnavailable,
    #[error("Local capture storage is unavailable. Capture did not save this capture.")]
    StorageUnavailable,
}

pub type Result<T> = std::result::Result<T, CaptureError>;
