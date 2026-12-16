//! Explicit, local-only microphone capture.
//!
//! CPAL owns the platform microphone stream; its callback only downmixes into
//! a fixed SPSC ring. A worker encrypts bounded PCM chunks into a private
//! recorder staging file. Stopping replays that encrypted staging stream twice
//! (digest, then CCAT publication) as a WAV reader, so neither the webview nor
//! a plaintext temporary file ever obtains microphone bytes.

use std::{
    collections::VecDeque,
    fs::{self, File, OpenOptions},
    io::{self, Read, Write},
    path::{Path, PathBuf},
    sync::{
        Arc, Mutex,
        atomic::{AtomicBool, AtomicU8, AtomicU64, Ordering},
    },
    thread::{self, JoinHandle},
    time::{Duration, Instant},
};

use chacha20poly1305::{
    XChaCha20Poly1305, XNonce,
    aead::{Aead, KeyInit, Payload},
};
use cpal::{
    SampleFormat, Stream,
    traits::{DeviceTrait, HostTrait, StreamTrait},
};
use ringbuf::{
    HeapRb,
    traits::{Consumer, Producer, Split},
};
use sha2::Digest;
#[cfg(unix)]
use std::os::unix::fs::{OpenOptionsExt, PermissionsExt};
use zeroize::{Zeroize, Zeroizing};

use crate::{
    capture::{AttachmentDescriptor, AttachmentRole, CaptureEnvelopeKind},
    error::{CaptureError, Result},
    key_store::EncryptionKey,
    spool::{AttachmentCaptureSaveOutcome, AttachmentInput, Spool},
};

#[path = "audio_stage_recovery.rs"]
mod audio_stage_recovery;
use audio_stage_recovery::{cleanup_unfinalized_staging, load_finalized_stages};

const STAGING_MAGIC: &[u8; 4] = b"CCAR";
const STAGING_VERSION: u8 = 1;
const STAGING_HEADER_LEN: usize = 4 + 1 + 4 + 1 + 1;
const FINALIZED_MAGIC: &[u8; 4] = b"CCAF";
const FINALIZED_VERSION: u8 = 1;
const FINALIZED_METADATA_PLAINTEXT_LEN: usize = 4 + 8 + 8;
const FINALIZED_METADATA_CIPHERTEXT_LEN: usize =
    FINALIZED_METADATA_PLAINTEXT_LEN + STAGING_TAG_BYTES;
const FINALIZED_METADATA_LEN: usize = 4 + 1 + 24 + 4 + FINALIZED_METADATA_CIPHERTEXT_LEN;
const STAGING_CHUNK_BYTES: usize = 64 * 1024;
const STAGING_TAG_BYTES: usize = 16;
const WAV_HEADER_BYTES: u64 = 44;
const MAX_WAV_BYTES: u64 = 120 * 1024 * 1024;
const MAX_DURATION_SECS: u64 = 5 * 60;
const FINALIZED_VERSION_V2: u8 = 2;
const FINALIZED_V2_PLAINTEXT_LEN: usize = FINALIZED_METADATA_PLAINTEXT_LEN + 1;
const FINALIZED_V2_METADATA_LEN: usize = FINALIZED_METADATA_LEN + 1;
const FINALIZED_V2_AAD_DOMAIN: &[u8] = b"pandatask-capture:audio-stage-finalization:v2\0";
const QUEUE_SECONDS: usize = 2;
const MAX_QUEUE_SAMPLES: usize = 1_000_000;
const FAULT_NONE: u8 = 0;
const FAULT_QUEUE_OVERRUN: u8 = 1;
const FAULT_DEVICE: u8 = 2;
const FAULT_LIMIT: u8 = 3;
const FAULT_STORAGE: u8 = 4;
// Legacy domains kept verbatim: staged and finalised audio in existing
// spools was sealed with them, so renaming them would break recovery.
const AAD_DOMAIN: &[u8] = b"carlina-compass:audio-stage-chunk:v1\0";
const FINALIZED_AAD_DOMAIN: &[u8] = b"carlina-compass:audio-stage-finalization:v1\0";

#[derive(Clone, Debug, PartialEq, Eq, serde::Serialize)]
#[serde(rename_all = "snake_case")]
pub enum AudioRecordingState {
    Idle,
    Recording,
    StoppedWithWarning,
    Finalizing,
}

#[derive(Clone, Debug, PartialEq, Eq, serde::Serialize)]
#[serde(rename_all = "snake_case")]
pub enum AudioSaveState {
    Saved,
    RepairPending,
}

#[derive(Clone, Debug, serde::Serialize)]
#[serde(rename_all = "camelCase")]
pub struct AudioRecordingStatus {
    pub state: AudioRecordingState,
    pub elapsed_ms: u64,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub sample_rate_hz: Option<u32>,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub warning: Option<String>,
}

#[derive(Clone, Debug, serde::Serialize)]
#[serde(rename_all = "camelCase")]
pub struct AudioCaptureReceipt {
    pub capture_id: String,
    pub duration_ms: u64,
    pub bytes: u64,
    #[serde(skip_serializing_if = "Option::is_none")]
    pub warning: Option<String>,
    pub state: AudioSaveState,
}

#[derive(Clone, Copy, Debug, Default, PartialEq, Eq, serde::Serialize)]
#[serde(rename_all = "camelCase")]
pub struct AudioRecoveryReport {
    pub recovered_count: u32,
    pub interrupted_count: u32,
    pub unreadable_count: u32,
}

struct CaptureControl {
    accepting: AtomicBool,
    fault: AtomicU8,
    captured_samples: AtomicU64,
}

impl CaptureControl {
    fn new() -> Self {
        Self {
            accepting: AtomicBool::new(true),
            fault: AtomicU8::new(FAULT_NONE),
            captured_samples: AtomicU64::new(0),
        }
    }

    fn fail(&self, fault: u8) {
        let _ = self
            .fault
            .compare_exchange(FAULT_NONE, fault, Ordering::AcqRel, Ordering::Acquire);
        self.accepting.store(false, Ordering::Release);
    }
}

struct ActiveRecording {
    stream: Stream,
    control: Arc<CaptureControl>,
    started: Instant,
    sample_rate_hz: u32,
    staging_path: PathBuf,
    worker: JoinHandle<Result<FinishedStaging>>,
}

struct FinalizingRecording {
    stage: FinishedStaging,
    warning: Option<String>,
}

enum RecordingState {
    Active(ActiveRecording),
    Finalizing(FinalizingRecording),
}

/// Only commands touch this mutex. The CPAL callback owns only its SPSC
/// producer and atomics, never this object or a normal mutex.
pub struct AudioRecorder {
    recovery_queue: Mutex<VecDeque<FinishedStaging>>,
    recording: Mutex<Option<RecordingState>>,
    // Serializes start/stop/cancel publication work. The real-time callback
    // cannot reach this lock: it has only its producer and atomics.
    operation: Mutex<()>,
}

impl Default for AudioRecorder {
    fn default() -> Self {
        Self {
            recovery_queue: Mutex::new(VecDeque::new()),
            recording: Mutex::new(None),
            operation: Mutex::new(()),
        }
    }
}

impl AudioRecorder {
    /// Runs a window-management action only while no voice artifact needs a
    /// visible user decision. Holding the operation lock across `action`
    /// closes the race where an independent start could otherwise begin after
    /// a status check but before the compact window actually hides.
    pub fn while_idle<T>(&self, action: impl FnOnce() -> Result<T>) -> Result<T> {
        let _operation = self
            .operation
            .lock()
            .map_err(|_| CaptureError::StorageUnavailable)?;
        let recording = self
            .recording
            .lock()
            .map_err(|_| CaptureError::StorageUnavailable)?;
        if recording.is_some() {
            return Err(CaptureError::AudioRecordingInProgress);
        }
        drop(recording);
        action()
    }

    pub fn status(&self) -> Result<AudioRecordingStatus> {
        let recording = self
            .recording
            .lock()
            .map_err(|_| CaptureError::StorageUnavailable)?;
        let Some(recording) = recording.as_ref() else {
            return Ok(AudioRecordingStatus {
                state: AudioRecordingState::Idle,
                elapsed_ms: 0,
                sample_rate_hz: None,
                warning: None,
            });
        };
        match recording {
            RecordingState::Active(active) => {
                let fault = active.control.fault.load(Ordering::Acquire);
                Ok(AudioRecordingStatus {
                    state: if fault == FAULT_NONE {
                        AudioRecordingState::Recording
                    } else {
                        AudioRecordingState::StoppedWithWarning
                    },
                    elapsed_ms: u64::try_from(active.started.elapsed().as_millis())
                        .unwrap_or(u64::MAX),
                    sample_rate_hz: Some(active.sample_rate_hz),
                    warning: fault_message(fault).map(str::to_owned),
                })
            }
            RecordingState::Finalizing(finalizing) => Ok(AudioRecordingStatus {
                state: AudioRecordingState::Finalizing,
                elapsed_ms: finalizing.stage.duration_ms()?,
                sample_rate_hz: Some(finalizing.stage.sample_rate_hz),
                warning: Some(
                    "Voice note is finalized locally and ready to retry saving.".to_owned(),
                ),
            }),
        }
    }

    /// Starts the default platform input after an explicit webview command.
    /// No startup, focus, or background action ever invokes this function.
    pub fn start(&self, spool_parent: &Path, key: &EncryptionKey) -> Result<AudioRecordingStatus> {
        let _operation = self
            .operation
            .lock()
            .map_err(|_| CaptureError::StorageUnavailable)?;
        let mut recording = self
            .recording
            .lock()
            .map_err(|_| CaptureError::StorageUnavailable)?;
        if recording.is_some() {
            return Err(CaptureError::AudioRecordingInProgress);
        }
        let root = staging_root(spool_parent);
        cleanup_unfinalized_staging(&root)?;
        let recording_id = uuid::Uuid::now_v7().to_string();
        let host = cpal::default_host();
        let device = host
            .default_input_device()
            .ok_or(CaptureError::AudioInputUnavailable)?;
        let supported = device
            .default_input_config()
            .map_err(|_| CaptureError::AudioInputUnavailable)?;
        let config = supported.config();
        let channels = usize::from(config.channels);
        if channels == 0 || config.sample_rate == 0 {
            return Err(CaptureError::AudioInputUnavailable);
        }
        let sample_rate_hz = config.sample_rate;
        let queue_capacity = usize::try_from(sample_rate_hz)
            .ok()
            .and_then(|rate| rate.checked_mul(QUEUE_SECONDS))
            .filter(|capacity| (1..=MAX_QUEUE_SAMPLES).contains(capacity))
            .ok_or(CaptureError::AudioInputUnavailable)?;
        let stage = AudioStageWriter::create(&root, key, &recording_id, sample_rate_hz)?;
        let staging_path = stage.path.clone();
        let control = Arc::new(CaptureControl::new());
        let (producer, consumer) = HeapRb::<i16>::new(queue_capacity).split();
        let worker_control = Arc::clone(&control);
        let worker = match thread::Builder::new()
            .name("capture-audio-stage".to_owned())
            .spawn(move || drain_to_stage(consumer, stage, worker_control, sample_rate_hz))
        {
            Ok(worker) => worker,
            Err(_) => {
                let _ = remove_private_staging_file(&staging_path);
                return Err(CaptureError::AudioInputUnavailable);
            }
        };
        let stream = match build_stream(
            &device,
            &config,
            supported.sample_format(),
            channels,
            producer,
            Arc::clone(&control),
        ) {
            Ok(stream) => stream,
            Err(error) => {
                control.accepting.store(false, Ordering::Release);
                let _ = worker.join();
                let _ = remove_private_staging_file(&staging_path);
                return Err(error);
            }
        };
        if stream.play().is_err() {
            control.fail(FAULT_DEVICE);
            drop(stream);
            let _ = worker.join();
            let _ = remove_private_staging_file(&staging_path);
            return Err(CaptureError::AudioInputUnavailable);
        }
        *recording = Some(RecordingState::Active(ActiveRecording {
            stream,
            control,
            started: Instant::now(),
            sample_rate_hz,
            staging_path,
            worker,
        }));
        Ok(AudioRecordingStatus {
            state: AudioRecordingState::Recording,
            elapsed_ms: 0,
            sample_rate_hz: Some(sample_rate_hz),
            warning: None,
        })
    }

    /// Stops the hardware stream and returns a streamable, still-encrypted
    /// staging artifact. Persistence into the capture spool happens separately
    /// before the caller may report a saved recording to the UI.
    fn finish_active_recording(active: ActiveRecording) -> Result<FinalizingRecording> {
        let staging_path = active.staging_path.clone();
        active.control.accepting.store(false, Ordering::Release);
        let _ = active.stream.pause();
        drop(active.stream);
        let fault = active.control.fault.load(Ordering::Acquire);
        Self::finalize_worker_result(&staging_path, active.worker.join(), fault)
    }

    fn finalize_worker_result(
        _staging_path: &Path,
        worker_result: std::thread::Result<Result<FinishedStaging>>,
        fault: u8,
    ) -> Result<FinalizingRecording> {
        let finished = match worker_result {
            Ok(Ok(finished)) => finished,
            Ok(Err(CaptureError::StorageUnavailable)) => {
                return Err(CaptureError::AudioStorageFailed);
            }
            Ok(Err(_)) | Err(_) => {
                return Err(CaptureError::AudioCaptureFailed);
            }
        };
        Ok(FinalizingRecording {
            stage: finished,
            warning: fault_message(fault).map(str::to_owned),
        })
    }

    fn take_recording(&self) -> Result<RecordingState> {
        self.recording
            .lock()
            .map_err(|_| CaptureError::StorageUnavailable)?
            .take()
            .ok_or(CaptureError::AudioRecordingNotActive)
    }

    pub fn cancel(&self) -> Result<bool> {
        let _operation = self
            .operation
            .lock()
            .map_err(|_| CaptureError::StorageUnavailable)?;
        let recording = self
            .recording
            .lock()
            .map_err(|_| CaptureError::StorageUnavailable)?
            .take();
        let Some(recording) = recording else {
            return Ok(false);
        };
        match recording {
            RecordingState::Active(active) => {
                active.control.accepting.store(false, Ordering::Release);
                let _ = active.stream.pause();
                drop(active.stream);
                let worker_result = active.worker.join();
                // A cancel owns the encrypted recorder staging artifact even
                // if its worker encountered a device or disk failure. It never
                // creates a capture, and it must not leave an otherwise
                // replayable voice note behind for later accidental publication.
                if let Ok(Ok(stage)) = worker_result {
                    stage.remove()?;
                } else {
                    remove_private_staging_file(&active.staging_path)?;
                }
            }
            RecordingState::Finalizing(finalizing) => {
                if let Err(error) = finalizing.stage.remove() {
                    // A failed explicit discard must keep the authenticated
                    // finalization decision visible. Dropping it here would
                    // make the next start look like an orphan-cleanup case.
                    *self
                        .recording
                        .lock()
                        .map_err(|_| CaptureError::StorageUnavailable)? =
                        Some(RecordingState::Finalizing(finalizing));
                    return Err(error);
                }
            }
        }
        self.promote_next_recovery()?;
        Ok(true)
    }

    /// Restores authenticated finalized records and interrupted prefixes only
    /// after the caller has verified the spool key. Corrupt records remain in
    /// protected quarantine and cannot block unrelated recovered recordings.
    pub fn recover_finalized<K: crate::key_store::KeyProvider>(
        &self,
        spool_parent: &Path,
        key: &EncryptionKey,
        spool: &mut Spool<K>,
    ) -> Result<AudioRecoveryReport> {
        let _operation = self
            .operation
            .lock()
            .map_err(|_| CaptureError::StorageUnavailable)?;
        let mut recording = self
            .recording
            .lock()
            .map_err(|_| CaptureError::StorageUnavailable)?;
        let mut queue = self
            .recovery_queue
            .lock()
            .map_err(|_| CaptureError::StorageUnavailable)?;
        if recording.is_some() || !queue.is_empty() {
            return Err(CaptureError::AudioRecordingInProgress);
        }
        let (stages, mut report) = load_finalized_stages(&staging_root(spool_parent), key)?;
        for stage in stages {
            if spool.has_attachment_id(&stage.recording_id)? {
                spool.repair_attachment_publication()?;
                stage.remove()?;
                continue;
            }
            report.recovered_count = report.recovered_count.saturating_add(1);
            if stage.interrupted {
                report.interrupted_count = report.interrupted_count.saturating_add(1);
            }
            queue.push_back(stage);
        }
        if let Some(stage) = queue.pop_front() {
            *recording = Some(RecordingState::Finalizing(FinalizingRecording {
                stage,
                warning: Some("Recovered voice note awaiting Save or Discard.".to_owned()),
            }));
        }
        Ok(report)
    }

    pub(crate) fn current_recording_interrupted(&self) -> Result<bool> {
        let recording = self
            .recording
            .lock()
            .map_err(|_| CaptureError::StorageUnavailable)?;
        Ok(
            matches!(recording.as_ref(), Some(RecordingState::Finalizing(finalizing)) if finalizing.stage.interrupted),
        )
    }

    fn promote_next_recovery(&self) -> Result<()> {
        let mut recording = self
            .recording
            .lock()
            .map_err(|_| CaptureError::StorageUnavailable)?;
        if recording.is_none() {
            let mut queue = self
                .recovery_queue
                .lock()
                .map_err(|_| CaptureError::StorageUnavailable)?;
            if let Some(stage) = queue.pop_front() {
                *recording = Some(RecordingState::Finalizing(FinalizingRecording {
                    stage,
                    warning: Some("Recovered voice note awaiting Save or Discard.".to_owned()),
                }));
            }
        }
        Ok(())
    }

    pub fn stop_and_save<K: crate::key_store::KeyProvider>(
        &self,
        spool: &mut Spool<K>,
    ) -> Result<AudioCaptureReceipt> {
        let _operation = self
            .operation
            .lock()
            .map_err(|_| CaptureError::StorageUnavailable)?;
        let recording = self.take_recording()?;
        let finalizing = match recording {
            RecordingState::Active(active) => Self::finish_active_recording(active)?,
            RecordingState::Finalizing(finalizing) => finalizing,
        };
        match finalizing
            .stage
            .save_into(spool, finalizing.warning.clone(), None)
        {
            Ok(receipt) => {
                self.promote_next_recovery()?;
                Ok(receipt)
            }
            Err(error) => {
                // A pre-commit error has no durable spool journal, so the
                // encrypted recorder stage is the only copy and remains
                // available for an explicit retry or discard.
                *self
                    .recording
                    .lock()
                    .map_err(|_| CaptureError::StorageUnavailable)? =
                    Some(RecordingState::Finalizing(finalizing));
                Err(error)
            }
        }
    }

    /// Finalizes the current recorder stage into a separate voice child of an
    /// already-durable screenshot. If the spool transaction fails, the stage
    /// stays finalized and visible for retry or explicit discard just like an
    /// ordinary voice note.
    pub fn stop_and_save_annotation<K: crate::key_store::KeyProvider>(
        &self,
        spool: &mut Spool<K>,
        parent_capture_id: &str,
    ) -> Result<AudioCaptureReceipt> {
        let _operation = self
            .operation
            .lock()
            .map_err(|_| CaptureError::StorageUnavailable)?;
        let recording = self.take_recording()?;
        let finalizing = match recording {
            RecordingState::Active(active) => Self::finish_active_recording(active)?,
            RecordingState::Finalizing(finalizing) => finalizing,
        };
        match finalizing
            .stage
            .save_into(spool, finalizing.warning.clone(), Some(parent_capture_id))
        {
            Ok(receipt) => {
                self.promote_next_recovery()?;
                Ok(receipt)
            }
            Err(error) => {
                *self
                    .recording
                    .lock()
                    .map_err(|_| CaptureError::StorageUnavailable)? =
                    Some(RecordingState::Finalizing(finalizing));
                Err(error)
            }
        }
    }
}

fn fault_message(fault: u8) -> Option<&'static str> {
    match fault {
        FAULT_NONE => None,
        FAULT_QUEUE_OVERRUN => Some("Recording stopped because Capture could not keep up."),
        FAULT_DEVICE => Some("Recording stopped because the microphone became unavailable."),
        FAULT_LIMIT => Some("Recording stopped at Capture’s five-minute or 120 MiB limit."),
        FAULT_STORAGE => Some("Recording stopped because protected local storage failed."),
        _ => Some("Recording stopped safely."),
    }
}

fn build_stream(
    device: &cpal::Device,
    config: &cpal::StreamConfig,
    format: SampleFormat,
    channels: usize,
    producer: ringbuf::HeapProd<i16>,
    control: Arc<CaptureControl>,
) -> Result<Stream> {
    match format {
        SampleFormat::I16 => build_i16_stream(device, config, channels, producer, control),
        SampleFormat::U16 => build_u16_stream(device, config, channels, producer, control),
        SampleFormat::F32 => build_f32_stream(device, config, channels, producer, control),
        _ => Err(CaptureError::AudioInputUnavailable),
    }
}

fn build_i16_stream(
    device: &cpal::Device,
    config: &cpal::StreamConfig,
    channels: usize,
    producer: ringbuf::HeapProd<i16>,
    control: Arc<CaptureControl>,
) -> Result<Stream> {
    build_typed_stream(device, config, channels, producer, control, |sample| sample)
}

fn build_u16_stream(
    device: &cpal::Device,
    config: &cpal::StreamConfig,
    channels: usize,
    producer: ringbuf::HeapProd<i16>,
    control: Arc<CaptureControl>,
) -> Result<Stream> {
    build_typed_stream(
        device,
        config,
        channels,
        producer,
        control,
        |sample: u16| (i32::from(sample) - 32_768) as i16,
    )
}

fn build_f32_stream(
    device: &cpal::Device,
    config: &cpal::StreamConfig,
    channels: usize,
    producer: ringbuf::HeapProd<i16>,
    control: Arc<CaptureControl>,
) -> Result<Stream> {
    build_typed_stream(
        device,
        config,
        channels,
        producer,
        control,
        |sample: f32| (sample.clamp(-1.0, 1.0) * f32::from(i16::MAX)).round() as i16,
    )
}

fn build_typed_stream<T>(
    device: &cpal::Device,
    config: &cpal::StreamConfig,
    channels: usize,
    mut producer: ringbuf::HeapProd<i16>,
    control: Arc<CaptureControl>,
    convert: fn(T) -> i16,
) -> Result<Stream>
where
    T: cpal::SizedSample + Copy + 'static,
{
    let callback_control = Arc::clone(&control);
    let error_control = control;
    device
        .build_input_stream(
            *config,
            move |data: &[T], _| {
                push_interleaved(data, channels, &mut producer, &callback_control, convert)
            },
            move |_error| error_control.fail(FAULT_DEVICE),
            None,
        )
        .map_err(|_| CaptureError::AudioInputUnavailable)
}

fn push_interleaved<T: Copy>(
    data: &[T],
    channels: usize,
    producer: &mut ringbuf::HeapProd<i16>,
    control: &CaptureControl,
    convert: fn(T) -> i16,
) {
    // This runs on CPAL's real-time callback: no locks, I/O, allocation, or
    // encryption. A full fixed SPSC queue is a terminal, surfaced condition.
    for frame in data.chunks_exact(channels) {
        if !control.accepting.load(Ordering::Acquire) {
            return;
        }
        let sum = frame.iter().fold(0_i32, |current, sample| {
            current.saturating_add(i32::from(convert(*sample)))
        });
        let mono = (sum / i32::try_from(channels).unwrap_or(1)) as i16;
        if producer.try_push(mono).is_err() {
            control.fail(FAULT_QUEUE_OVERRUN);
            return;
        }
        control.captured_samples.fetch_add(1, Ordering::Relaxed);
    }
}

fn drain_to_stage(
    mut consumer: ringbuf::HeapCons<i16>,
    mut stage: AudioStageWriter,
    control: Arc<CaptureControl>,
    sample_rate_hz: u32,
) -> Result<FinishedStaging> {
    let max_samples = max_pcm_samples(sample_rate_hz)?;
    let mut samples = Zeroizing::new(vec![0_i16; STAGING_CHUNK_BYTES / 2]);
    let result: Result<()> = (|| loop {
        let count = consumer.pop_slice(&mut samples);
        if count > 0 {
            let remaining = max_samples.saturating_sub(stage.sample_count);
            let allowed = usize::try_from(remaining).unwrap_or(usize::MAX).min(count);
            if allowed > 0 {
                stage.write_samples(&samples[..allowed])?;
            }
            if allowed != count || stage.sample_count >= max_samples {
                control.fail(FAULT_LIMIT);
            }
            continue;
        }
        if !control.accepting.load(Ordering::Acquire) {
            break Ok(());
        }
        thread::sleep(Duration::from_millis(4));
    })();
    samples.zeroize();
    let result = result.and_then(|()| stage.finish());
    if matches!(result, Err(CaptureError::StorageUnavailable)) {
        control.fail(FAULT_STORAGE);
    }
    result
}

fn max_pcm_samples(sample_rate_hz: u32) -> Result<u64> {
    let duration_bound = u64::from(sample_rate_hz)
        .checked_mul(MAX_DURATION_SECS)
        .ok_or(CaptureError::CaptureTooLarge)?;
    let size_bound = MAX_WAV_BYTES
        .checked_sub(WAV_HEADER_BYTES)
        .ok_or(CaptureError::CaptureTooLarge)?
        / 2;
    Ok(duration_bound.min(size_bound))
}

fn validate_stage_rate(sample_rate_hz: u32) -> Result<()> {
    if sample_rate_hz == 0 || u64::from(sample_rate_hz) > (MAX_QUEUE_SAMPLES / QUEUE_SECONDS) as u64
    {
        return Err(CaptureError::UnreadableCapture);
    }
    Ok(())
}

fn validate_stage_counts(rate: u32, samples: u64, chunks: u64) -> Result<()> {
    validate_stage_rate(rate)?;
    if samples == 0 || chunks == 0 || chunks > samples || samples > max_pcm_samples(rate)? {
        return Err(CaptureError::UnreadableCapture);
    }
    Ok(())
}

struct AudioStageWriter {
    path: PathBuf,
    file: File,
    key: Zeroizing<[u8; 32]>,
    recording_id: String,
    sample_rate_hz: u32,
    next_chunk: u64,
    sample_count: u64,
    samples_since_sync: u64,
    #[cfg(test)]
    checkpoint_syncs: u64,
    #[cfg(test)]
    test_fail_write: bool,
    #[cfg(test)]
    test_fail_sync: bool,
}

impl AudioStageWriter {
    fn create(
        root: &Path,
        key: &EncryptionKey,
        recording_id: &str,
        sample_rate_hz: u32,
    ) -> Result<Self> {
        validate_stage_rate(sample_rate_hz)?;
        ensure_private_directory(root)?;
        let path = root.join(format!("{recording_id}.ccar"));
        let mut file = open_private_new_file(&path)?;
        file.write_all(STAGING_MAGIC)
            .map_err(|_| CaptureError::StorageUnavailable)?;
        file.write_all(&[STAGING_VERSION])
            .map_err(|_| CaptureError::StorageUnavailable)?;
        file.write_all(&sample_rate_hz.to_be_bytes())
            .map_err(|_| CaptureError::StorageUnavailable)?;
        file.write_all(&[1, 16])
            .map_err(|_| CaptureError::StorageUnavailable)?;
        file.sync_all()
            .map_err(|_| CaptureError::StorageUnavailable)?;
        sync_private_directory(root)?;
        Ok(Self {
            path,
            file,
            key: Zeroizing::new(*key.as_bytes()),
            recording_id: recording_id.to_owned(),
            sample_rate_hz,
            next_chunk: 0,
            sample_count: 0,
            samples_since_sync: 0,
            #[cfg(test)]
            checkpoint_syncs: 0,
            #[cfg(test)]
            test_fail_write: false,
            #[cfg(test)]
            test_fail_sync: false,
        })
    }

    fn write_samples(&mut self, samples: &[i16]) -> Result<()> {
        let incoming = u64::try_from(samples.len()).map_err(|_| CaptureError::CaptureTooLarge)?;
        if incoming == 0 {
            return Ok(());
        }
        if self
            .sample_count
            .checked_add(incoming)
            .is_none_or(|count| count > max_pcm_samples(self.sample_rate_hz).unwrap_or(0))
        {
            return Err(CaptureError::CaptureTooLarge);
        }
        let mut remaining = samples;
        while !remaining.is_empty() {
            let checkpoint_remaining =
                usize::try_from(u64::from(self.sample_rate_hz) - self.samples_since_sync)
                    .map_err(|_| CaptureError::StorageUnavailable)?;
            let count = remaining
                .len()
                .min(STAGING_CHUNK_BYTES / 2)
                .min(checkpoint_remaining);
            self.write_chunk(&remaining[..count])?;
            self.samples_since_sync += count as u64;
            if self.samples_since_sync == u64::from(self.sample_rate_hz) {
                #[cfg(test)]
                if self.test_fail_sync {
                    return Err(CaptureError::StorageUnavailable);
                }
                self.file
                    .sync_all()
                    .map_err(|_| CaptureError::StorageUnavailable)?;
                self.samples_since_sync = 0;
                #[cfg(test)]
                {
                    self.checkpoint_syncs += 1;
                }
            }
            remaining = &remaining[count..];
        }
        Ok(())
    }

    fn write_chunk(&mut self, samples: &[i16]) -> Result<()> {
        #[cfg(test)]
        if self.test_fail_write {
            return Err(CaptureError::StorageUnavailable);
        }
        let mut bytes = Zeroizing::new(Vec::with_capacity(samples.len() * 2));
        for sample in samples {
            bytes.extend_from_slice(&sample.to_le_bytes());
        }
        let nonce = random_nonce()?;
        let cipher = XChaCha20Poly1305::new((&*self.key).into());
        let aad = stage_aad(&self.recording_id, self.sample_rate_hz, self.next_chunk);
        let nonce_for_cipher =
            XNonce::try_from(nonce.as_slice()).map_err(|_| CaptureError::StorageUnavailable)?;
        let ciphertext = cipher
            .encrypt(
                &nonce_for_cipher,
                Payload {
                    msg: &bytes,
                    aad: &aad,
                },
            )
            .map_err(|_| CaptureError::StorageUnavailable)?;
        let ciphertext_len =
            u32::try_from(ciphertext.len()).map_err(|_| CaptureError::CaptureTooLarge)?;
        self.file
            .write_all(&nonce)
            .map_err(|_| CaptureError::StorageUnavailable)?;
        self.file
            .write_all(&ciphertext_len.to_be_bytes())
            .map_err(|_| CaptureError::StorageUnavailable)?;
        self.file
            .write_all(&ciphertext)
            .map_err(|_| CaptureError::StorageUnavailable)?;
        bytes.zeroize();
        self.next_chunk = self
            .next_chunk
            .checked_add(1)
            .ok_or(CaptureError::CaptureTooLarge)?;
        self.sample_count = self
            .sample_count
            .checked_add(u64::try_from(samples.len()).map_err(|_| CaptureError::CaptureTooLarge)?)
            .ok_or(CaptureError::CaptureTooLarge)?;
        Ok(())
    }

    fn finish(self) -> Result<FinishedStaging> {
        #[cfg(test)]
        if self.test_fail_sync {
            return Err(CaptureError::StorageUnavailable);
        }
        self.file
            .sync_all()
            .map_err(|_| CaptureError::StorageUnavailable)?;
        sync_private_directory(self.path.parent().ok_or(CaptureError::StorageUnavailable)?)?;
        if self.sample_count == 0 {
            return Err(CaptureError::AudioCaptureEmpty);
        }
        let metadata_path = write_finalized_metadata(
            &self.path,
            &EncryptionKey::from_bytes(&*self.key)?,
            &self.recording_id,
            self.sample_rate_hz,
            self.sample_count,
            self.next_chunk,
            false,
        )?;
        Ok(FinishedStaging {
            path: self.path,
            metadata_path,
            key: self.key,
            recording_id: self.recording_id,
            sample_rate_hz: self.sample_rate_hz,
            sample_count: self.sample_count,
            chunk_count: self.next_chunk,
            interrupted: false,
        })
    }
}

struct FinishedStaging {
    path: PathBuf,
    metadata_path: PathBuf,
    key: Zeroizing<[u8; 32]>,
    recording_id: String,
    sample_rate_hz: u32,
    sample_count: u64,
    chunk_count: u64,
    interrupted: bool,
}

impl FinishedStaging {
    fn wav_bytes(&self) -> Result<u64> {
        WAV_HEADER_BYTES
            .checked_add(
                self.sample_count
                    .checked_mul(2)
                    .ok_or(CaptureError::CaptureTooLarge)?,
            )
            .ok_or(CaptureError::CaptureTooLarge)
    }

    fn duration_ms(&self) -> Result<u64> {
        self.sample_count
            .checked_mul(1_000)
            .ok_or(CaptureError::CaptureTooLarge)
            .map(|value| value / u64::from(self.sample_rate_hz))
    }

    fn reader(&self) -> Result<StagingWavReader> {
        let key = EncryptionKey::from_bytes(&*self.key)?;
        StagingWavReader::open(
            &self.path,
            &key,
            &self.recording_id,
            self.sample_rate_hz,
            self.sample_count,
            self.chunk_count,
            self.interrupted,
        )
    }

    fn save_into<K: crate::key_store::KeyProvider>(
        &self,
        spool: &mut Spool<K>,
        warning: Option<String>,
        annotation_parent_capture_id: Option<&str>,
    ) -> Result<AudioCaptureReceipt> {
        let bytes = self.wav_bytes()?;
        let mut digest_reader = self.reader()?;
        let mut digest = sha2::Sha256::new();
        let mut buffer = Zeroizing::new([0_u8; STAGING_CHUNK_BYTES]);
        loop {
            let read = digest_reader
                .read(&mut *buffer)
                .map_err(|_| CaptureError::UnreadableCapture)?;
            if read == 0 {
                break;
            }
            digest.update(&buffer[..read]);
        }
        buffer.zeroize();
        let descriptor = AttachmentDescriptor {
            // The opaque recorder ID is also the durable attachment ID. On a
            // crash after the spool transaction commits, restart can therefore
            // distinguish its encrypted duplicate recorder stage from a
            // pre-commit finalization that still needs a user decision.
            attachment_id: self.recording_id.clone(),
            role: AttachmentRole::Audio,
            media_type: "audio/wav".to_owned(),
            expected_size: bytes,
            sha256: hex_lower(&digest.finalize()),
            filename: Some(format!(
                "{}-{}.wav",
                if self.interrupted {
                    "interrupted-recording"
                } else {
                    "voice-recording"
                },
                self.recording_id
            )),
            dimensions: None,
            duration_ms: Some(self.duration_ms()?),
        };
        let outcome = match annotation_parent_capture_id {
            Some(parent_capture_id) => spool.save_related_attachment_capture_with_outcome(
                CaptureEnvelopeKind::Voice,
                None,
                AttachmentInput {
                    descriptor,
                    reader: self.reader()?,
                },
                parent_capture_id,
            )?,
            None => spool.save_attachment_capture_with_outcome(
                CaptureEnvelopeKind::Voice,
                None,
                AttachmentInput {
                    descriptor,
                    reader: self.reader()?,
                },
            )?,
        };
        let (capture, state) = match outcome {
            AttachmentCaptureSaveOutcome::Committed(capture) => (capture, AudioSaveState::Saved),
            AttachmentCaptureSaveOutcome::RepairPending(capture) => {
                // The row plus encrypted CCAT staging journal are durable.
                // Repair now if possible; if it cannot run, reopening the
                // spool will replay exactly that journal. Either way this is
                // not a failed voice note or an invitation to re-record.
                let state = if spool.repair_attachment_publication().is_ok() {
                    AudioSaveState::Saved
                } else {
                    AudioSaveState::RepairPending
                };
                (capture, state)
            }
        };
        // The capture is durable before this cleanup. A failed cleanup may
        // leave only an encrypted duplicate, never a reason to repeat the
        // capture or overwrite its receipt on retry.
        let _ = self.remove();
        Ok(AudioCaptureReceipt {
            capture_id: capture.capture_id,
            duration_ms: self.duration_ms()?,
            bytes,
            warning,
            state,
        })
    }

    fn remove(&self) -> Result<()> {
        // Remove the stream first: a failed deletion leaves its authenticated
        // decision marker intact. An orphan marker is quarantined on restart.
        remove_private_staging_file(&self.path)?;
        remove_private_staging_file(&self.metadata_path)
    }
}

struct StagingWavReader {
    file: File,
    key: Zeroizing<[u8; 32]>,
    recording_id: String,
    sample_rate_hz: u32,
    expected_samples: u64,
    expected_chunks: u64,
    interrupted: bool,
    produced_samples: u64,
    chunk_index: u64,
    wav_header: [u8; 44],
    header_offset: usize,
    plaintext: Zeroizing<Vec<u8>>,
    offset: usize,
    finished: bool,
}

impl StagingWavReader {
    fn open(
        path: &Path,
        key: &EncryptionKey,
        recording_id: &str,
        sample_rate_hz: u32,
        expected_samples: u64,
        expected_chunks: u64,
        interrupted: bool,
    ) -> Result<Self> {
        validate_stage_counts(sample_rate_hz, expected_samples, expected_chunks)?;
        validate_private_regular_file(path)?;
        let mut file = open_private_readonly(path)?;
        let mut header = [0_u8; STAGING_HEADER_LEN];
        file.read_exact(&mut header)
            .map_err(|_| CaptureError::UnreadableCapture)?;
        if &header[..4] != STAGING_MAGIC
            || header[4] != STAGING_VERSION
            || u32::from_be_bytes(
                header[5..9]
                    .try_into()
                    .map_err(|_| CaptureError::UnreadableCapture)?,
            ) != sample_rate_hz
            || header[9] != 1
            || header[10] != 16
        {
            return Err(CaptureError::UnreadableCapture);
        }
        Ok(Self {
            file,
            key: Zeroizing::new(*key.as_bytes()),
            recording_id: recording_id.to_owned(),
            sample_rate_hz,
            expected_samples,
            expected_chunks,
            interrupted,
            produced_samples: 0,
            chunk_index: 0,
            wav_header: wav_header(sample_rate_hz, expected_samples)?,
            header_offset: 0,
            plaintext: Zeroizing::new(Vec::new()),
            offset: 0,
            finished: false,
        })
    }

    fn fill_plaintext(&mut self) -> io::Result<()> {
        if self.finished {
            return Ok(());
        }
        if self.chunk_index == self.expected_chunks {
            if self.produced_samples != self.expected_samples {
                return Err(io_error(CaptureError::UnreadableCapture));
            }
            if !self.interrupted {
                let mut trailing = [0_u8; 1];
                if self
                    .file
                    .read(&mut trailing)
                    .map_err(|_| io_error(CaptureError::UnreadableCapture))?
                    != 0
                {
                    return Err(io_error(CaptureError::UnreadableCapture));
                }
            }
            self.finished = true;
            return Ok(());
        }
        let mut nonce = [0_u8; 24];
        match self.file.read(&mut nonce[..1]) {
            Ok(0) => {
                self.finished = true;
                if self.produced_samples != self.expected_samples
                    || self.chunk_index != self.expected_chunks
                {
                    return Err(io_error(CaptureError::UnreadableCapture));
                }
                return Ok(());
            }
            Ok(1) => self
                .file
                .read_exact(&mut nonce[1..])
                .map_err(|_| io_error(CaptureError::UnreadableCapture))?,
            Ok(_) | Err(_) => return Err(io_error(CaptureError::UnreadableCapture)),
        }
        let mut length = [0_u8; 4];
        self.file
            .read_exact(&mut length)
            .map_err(|_| io_error(CaptureError::UnreadableCapture))?;
        let cipher_len = usize::try_from(u32::from_be_bytes(length))
            .map_err(|_| io_error(CaptureError::UnreadableCapture))?;
        if !(STAGING_TAG_BYTES..=STAGING_CHUNK_BYTES + STAGING_TAG_BYTES).contains(&cipher_len) {
            return Err(io_error(CaptureError::UnreadableCapture));
        }
        let mut ciphertext = Zeroizing::new(vec![0_u8; cipher_len]);
        self.file
            .read_exact(&mut ciphertext)
            .map_err(|_| io_error(CaptureError::UnreadableCapture))?;
        let cipher = XChaCha20Poly1305::new((&*self.key).into());
        let aad = stage_aad(&self.recording_id, self.sample_rate_hz, self.chunk_index);
        let nonce_for_cipher = XNonce::try_from(nonce.as_slice())
            .map_err(|_| io_error(CaptureError::UnreadableCapture))?;
        let plaintext = Zeroizing::new(
            cipher
                .decrypt(
                    &nonce_for_cipher,
                    Payload {
                        msg: &ciphertext,
                        aad: &aad,
                    },
                )
                .map_err(|_| io_error(CaptureError::UnreadableCapture))?,
        );
        ciphertext.zeroize();
        if plaintext.is_empty() || plaintext.len() % 2 != 0 {
            return Err(io_error(CaptureError::UnreadableCapture));
        }
        let samples = u64::try_from(plaintext.len() / 2)
            .map_err(|_| io_error(CaptureError::UnreadableCapture))?;
        self.produced_samples = self
            .produced_samples
            .checked_add(samples)
            .ok_or_else(|| io_error(CaptureError::UnreadableCapture))?;
        if self.produced_samples > self.expected_samples {
            return Err(io_error(CaptureError::UnreadableCapture));
        }
        self.chunk_index = self
            .chunk_index
            .checked_add(1)
            .ok_or_else(|| io_error(CaptureError::UnreadableCapture))?;
        self.plaintext = plaintext;
        self.offset = 0;
        Ok(())
    }
}

impl Read for StagingWavReader {
    fn read(&mut self, output: &mut [u8]) -> io::Result<usize> {
        if output.is_empty() {
            return Ok(0);
        }
        let mut written = 0;
        if self.header_offset < self.wav_header.len() {
            let count = (self.wav_header.len() - self.header_offset).min(output.len());
            output[..count]
                .copy_from_slice(&self.wav_header[self.header_offset..self.header_offset + count]);
            self.header_offset += count;
            written += count;
            if written == output.len() {
                return Ok(written);
            }
        }
        while written < output.len() {
            if self.offset == self.plaintext.len() {
                self.plaintext.zeroize();
                self.plaintext = Zeroizing::new(Vec::new());
                self.offset = 0;
                self.fill_plaintext()?;
                if self.finished {
                    break;
                }
            }
            let count = (self.plaintext.len() - self.offset).min(output.len() - written);
            output[written..written + count]
                .copy_from_slice(&self.plaintext[self.offset..self.offset + count]);
            self.offset += count;
            written += count;
        }
        Ok(written)
    }
}

fn wav_header(sample_rate_hz: u32, samples: u64) -> Result<[u8; 44]> {
    let data_bytes = samples
        .checked_mul(2)
        .ok_or(CaptureError::CaptureTooLarge)?;
    let riff_size = data_bytes
        .checked_add(36)
        .ok_or(CaptureError::CaptureTooLarge)?;
    let data_bytes = u32::try_from(data_bytes).map_err(|_| CaptureError::CaptureTooLarge)?;
    let riff_size = u32::try_from(riff_size).map_err(|_| CaptureError::CaptureTooLarge)?;
    let byte_rate = sample_rate_hz
        .checked_mul(2)
        .ok_or(CaptureError::CaptureTooLarge)?;
    let mut header = [0_u8; 44];
    header[0..4].copy_from_slice(b"RIFF");
    header[4..8].copy_from_slice(&riff_size.to_le_bytes());
    header[8..12].copy_from_slice(b"WAVE");
    header[12..16].copy_from_slice(b"fmt ");
    header[16..20].copy_from_slice(&16_u32.to_le_bytes());
    header[20..22].copy_from_slice(&1_u16.to_le_bytes());
    header[22..24].copy_from_slice(&1_u16.to_le_bytes());
    header[24..28].copy_from_slice(&sample_rate_hz.to_le_bytes());
    header[28..32].copy_from_slice(&byte_rate.to_le_bytes());
    header[32..34].copy_from_slice(&2_u16.to_le_bytes());
    header[34..36].copy_from_slice(&16_u16.to_le_bytes());
    header[36..40].copy_from_slice(b"data");
    header[40..44].copy_from_slice(&data_bytes.to_le_bytes());
    Ok(header)
}

fn staging_root(spool_parent: &Path) -> PathBuf {
    spool_parent.join("audio-recordings")
}

fn finalized_metadata_path(stage_path: &Path) -> Result<PathBuf> {
    let file_name = stage_path
        .file_name()
        .and_then(|value| value.to_str())
        .ok_or(CaptureError::StorageUnavailable)?;
    Ok(stage_path.with_file_name(format!("{file_name}.final")))
}

fn stage_recording_id(stage_path: &Path) -> Result<String> {
    let file_name = stage_path
        .file_name()
        .and_then(|value| value.to_str())
        .ok_or(CaptureError::StorageUnavailable)?;
    let recording_id = file_name
        .strip_suffix(".ccar")
        .ok_or(CaptureError::StorageUnavailable)?;
    let parsed =
        uuid::Uuid::parse_str(recording_id).map_err(|_| CaptureError::StorageUnavailable)?;
    if parsed.to_string() != recording_id {
        return Err(CaptureError::StorageUnavailable);
    }
    Ok(recording_id.to_owned())
}

fn finalized_state_aad(recording_id: &str, version: u8) -> Vec<u8> {
    let domain = if version == FINALIZED_VERSION {
        FINALIZED_AAD_DOMAIN
    } else {
        FINALIZED_V2_AAD_DOMAIN
    };
    let mut aad = Vec::with_capacity(domain.len() + recording_id.len());
    aad.extend_from_slice(domain);
    aad.extend_from_slice(recording_id.as_bytes());
    aad
}

fn write_finalized_metadata(
    stage_path: &Path,
    key: &EncryptionKey,
    recording_id: &str,
    sample_rate_hz: u32,
    sample_count: u64,
    chunk_count: u64,
    interrupted: bool,
) -> Result<PathBuf> {
    validate_stage_counts(sample_rate_hz, sample_count, chunk_count)?;
    let metadata_path = finalized_metadata_path(stage_path)?;
    if metadata_path
        .try_exists()
        .map_err(|_| CaptureError::StorageUnavailable)?
    {
        return Err(CaptureError::StorageUnavailable);
    }
    let parent = metadata_path
        .parent()
        .ok_or(CaptureError::StorageUnavailable)?;
    let temp_path = parent.join(format!(".{recording_id}.ccar.final.tmp"));
    if temp_path
        .try_exists()
        .map_err(|_| CaptureError::StorageUnavailable)?
    {
        return Err(CaptureError::StorageUnavailable);
    }
    let result = (|| -> Result<()> {
        let mut plaintext = Zeroizing::new([0_u8; FINALIZED_V2_PLAINTEXT_LEN]);
        plaintext[..4].copy_from_slice(&sample_rate_hz.to_be_bytes());
        plaintext[4..12].copy_from_slice(&sample_count.to_be_bytes());
        plaintext[12..20].copy_from_slice(&chunk_count.to_be_bytes());
        plaintext[20] = u8::from(interrupted);
        let nonce = random_nonce()?;
        let cipher = XChaCha20Poly1305::new(key.as_bytes().into());
        let aad = finalized_state_aad(recording_id, FINALIZED_VERSION_V2);
        let nonce_for_cipher =
            XNonce::try_from(nonce.as_slice()).map_err(|_| CaptureError::StorageUnavailable)?;
        let ciphertext = cipher
            .encrypt(
                &nonce_for_cipher,
                Payload {
                    msg: &*plaintext,
                    aad: &aad,
                },
            )
            .map_err(|_| CaptureError::StorageUnavailable)?;
        plaintext.zeroize();
        if ciphertext.len() != FINALIZED_V2_PLAINTEXT_LEN + STAGING_TAG_BYTES {
            return Err(CaptureError::StorageUnavailable);
        }
        let mut file = open_private_new_file(&temp_path)?;
        file.write_all(FINALIZED_MAGIC)
            .and_then(|()| file.write_all(&[FINALIZED_VERSION_V2]))
            .and_then(|()| file.write_all(&nonce))
            .and_then(|()| {
                file.write_all(
                    &u32::try_from(ciphertext.len())
                        .map_err(|_| io::Error::other("metadata length"))?
                        .to_be_bytes(),
                )
            })
            .and_then(|()| file.write_all(&ciphertext))
            .and_then(|()| file.sync_all())
            .map_err(|_| CaptureError::StorageUnavailable)?;
        // Windows will not atomically publish a path that is still held by
        // this process. Closing after the data sync also makes the rename the
        // only durable finalization commit point on every supported platform.
        drop(file);
        fs::rename(&temp_path, &metadata_path).map_err(|_| CaptureError::StorageUnavailable)?;
        sync_private_directory(parent)
    })();
    if result.is_err() {
        let _ = remove_private_staging_file(&temp_path);
    }
    result.map(|()| metadata_path)
}

fn load_finalized_metadata(
    stage_path: &Path,
    key: &EncryptionKey,
    recording_id: &str,
) -> Result<FinishedStaging> {
    validate_private_regular_file(stage_path)?;
    let metadata_path = finalized_metadata_path(stage_path)?;
    validate_private_regular_file(&metadata_path)?;
    let mut metadata = open_private_readonly(&metadata_path)?;
    let metadata_len = metadata
        .metadata()
        .map_err(|_| CaptureError::UnreadableCapture)?
        .len();
    if metadata_len != FINALIZED_METADATA_LEN as u64
        && metadata_len != FINALIZED_V2_METADATA_LEN as u64
    {
        return Err(CaptureError::UnreadableCapture);
    }
    let mut bytes = vec![0_u8; metadata_len as usize];
    metadata
        .read_exact(&mut bytes)
        .map_err(|_| CaptureError::UnreadableCapture)?;
    let version = bytes[4];
    let plaintext_len = match version {
        FINALIZED_VERSION => FINALIZED_METADATA_PLAINTEXT_LEN,
        FINALIZED_VERSION_V2 => FINALIZED_V2_PLAINTEXT_LEN,
        _ => return Err(CaptureError::UnreadableCapture),
    };
    let cipher_len = plaintext_len + STAGING_TAG_BYTES;
    if &bytes[..4] != FINALIZED_MAGIC
        || bytes.len() != 33 + cipher_len
        || u32::from_be_bytes(
            bytes[29..33]
                .try_into()
                .map_err(|_| CaptureError::UnreadableCapture)?,
        ) as usize
            != cipher_len
    {
        return Err(CaptureError::UnreadableCapture);
    }
    let cipher = XChaCha20Poly1305::new(key.as_bytes().into());
    let nonce = XNonce::try_from(&bytes[5..29]).map_err(|_| CaptureError::UnreadableCapture)?;
    let aad = finalized_state_aad(recording_id, version);
    let mut plaintext = Zeroizing::new(
        cipher
            .decrypt(
                &nonce,
                Payload {
                    msg: &bytes[33..],
                    aad: &aad,
                },
            )
            .map_err(|_| CaptureError::UnreadableCapture)?,
    );
    if plaintext.len() != plaintext_len {
        return Err(CaptureError::UnreadableCapture);
    }
    let sample_rate_hz = u32::from_be_bytes(
        plaintext[..4]
            .try_into()
            .map_err(|_| CaptureError::UnreadableCapture)?,
    );
    let sample_count = u64::from_be_bytes(
        plaintext[4..12]
            .try_into()
            .map_err(|_| CaptureError::UnreadableCapture)?,
    );
    let chunk_count = u64::from_be_bytes(
        plaintext[12..20]
            .try_into()
            .map_err(|_| CaptureError::UnreadableCapture)?,
    );
    let interrupted = if version == FINALIZED_VERSION_V2 {
        if plaintext[20] & !1 != 0 {
            return Err(CaptureError::UnreadableCapture);
        }
        plaintext[20] & 1 != 0
    } else {
        false
    };
    plaintext.zeroize();
    validate_stage_counts(sample_rate_hz, sample_count, chunk_count)?;
    let finished = FinishedStaging {
        path: stage_path.to_path_buf(),
        metadata_path,
        key: Zeroizing::new(*key.as_bytes()),
        recording_id: recording_id.to_owned(),
        sample_rate_hz,
        sample_count,
        chunk_count,
        interrupted,
    };
    let mut reader = finished.reader()?;
    io::copy(&mut reader, &mut io::sink()).map_err(|_| CaptureError::UnreadableCapture)?;
    Ok(finished)
}

fn remove_private_staging_file(path: &Path) -> Result<()> {
    match fs::remove_file(path) {
        Ok(()) => {
            if let Some(parent) = path.parent() {
                sync_private_directory(parent)?;
            }
            Ok(())
        }
        Err(error) if error.kind() == io::ErrorKind::NotFound => Ok(()),
        Err(_) => Err(CaptureError::StorageUnavailable),
    }
}

fn stage_aad(recording_id: &str, sample_rate_hz: u32, chunk_index: u64) -> Vec<u8> {
    let mut aad = Vec::with_capacity(AAD_DOMAIN.len() + recording_id.len() + 12);
    aad.extend_from_slice(AAD_DOMAIN);
    aad.extend_from_slice(recording_id.as_bytes());
    aad.extend_from_slice(&sample_rate_hz.to_be_bytes());
    aad.extend_from_slice(&chunk_index.to_be_bytes());
    aad
}

fn random_nonce() -> Result<[u8; 24]> {
    let mut nonce = [0_u8; 24];
    getrandom::fill(&mut nonce).map_err(|_| CaptureError::StorageUnavailable)?;
    Ok(nonce)
}

fn ensure_private_directory(path: &Path) -> Result<()> {
    fs::create_dir_all(path).map_err(|_| CaptureError::StorageUnavailable)?;
    let metadata = fs::symlink_metadata(path).map_err(|_| CaptureError::StorageUnavailable)?;
    if metadata.file_type().is_symlink() || !metadata.is_dir() {
        return Err(CaptureError::StorageUnavailable);
    }
    #[cfg(unix)]
    {
        fs::set_permissions(path, fs::Permissions::from_mode(0o700))
            .map_err(|_| CaptureError::StorageUnavailable)?;
        if fs::metadata(path)
            .map_err(|_| CaptureError::StorageUnavailable)?
            .permissions()
            .mode()
            & 0o077
            != 0
        {
            return Err(CaptureError::StorageUnavailable);
        }
    }
    Ok(())
}

fn open_private_new_file(path: &Path) -> Result<File> {
    let mut options = OpenOptions::new();
    options.write(true).create_new(true);
    #[cfg(unix)]
    options
        .mode(0o600)
        .custom_flags(i32::try_from(rustix::fs::OFlags::NOFOLLOW.bits()).expect("O_NOFOLLOW"));
    options
        .open(path)
        .map_err(|_| CaptureError::StorageUnavailable)
}

fn open_private_readonly(path: &Path) -> Result<File> {
    let mut options = OpenOptions::new();
    options.read(true);
    #[cfg(unix)]
    options.custom_flags(i32::try_from(rustix::fs::OFlags::NOFOLLOW.bits()).expect("O_NOFOLLOW"));
    options
        .open(path)
        .map_err(|_| CaptureError::UnreadableCapture)
}

fn validate_private_regular_file(path: &Path) -> Result<()> {
    let metadata = fs::symlink_metadata(path).map_err(|_| CaptureError::UnreadableCapture)?;
    if metadata.file_type().is_symlink() || !metadata.is_file() {
        return Err(CaptureError::UnreadableCapture);
    }
    #[cfg(unix)]
    if metadata.permissions().mode() & 0o077 != 0 {
        return Err(CaptureError::UnreadableCapture);
    }
    Ok(())
}

fn sync_private_directory(path: &Path) -> Result<()> {
    #[cfg(unix)]
    File::open(path)
        .and_then(|directory| directory.sync_all())
        .map_err(|_| CaptureError::StorageUnavailable)?;
    #[cfg(not(unix))]
    let _ = path;
    Ok(())
}

fn hex_lower(bytes: &[u8]) -> String {
    let mut value = String::with_capacity(bytes.len() * 2);
    for byte in bytes {
        use std::fmt::Write as _;
        let _ = write!(value, "{byte:02x}");
    }
    value
}

fn io_error(error: CaptureError) -> io::Error {
    io::Error::new(io::ErrorKind::InvalidData, error.to_string())
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::{
        key_store::{EncryptionKey, TestKeyProvider},
        spool::Spool,
    };

    fn key() -> EncryptionKey {
        EncryptionKey::from_bytes(&[7_u8; 32]).expect("key")
    }

    fn finalized_stage(root: &Path, recording_id: &str) -> FinishedStaging {
        let mut stage =
            AudioStageWriter::create(root, &key(), recording_id, 16_000).expect("stage");
        stage
            .write_samples(&[0, 1_000, -1_000, 2_000])
            .expect("samples");
        stage.finish().expect("finish")
    }

    fn recorder_with_finalizing(stage: FinishedStaging) -> AudioRecorder {
        let recorder = AudioRecorder::default();
        *recorder.recording.lock().expect("recording state") =
            Some(RecordingState::Finalizing(FinalizingRecording {
                stage,
                warning: None,
            }));
        recorder
    }

    #[test]
    fn encrypted_stage_replays_exact_mono_pcm_wav_without_plaintext_file() {
        let directory = tempfile::tempdir().expect("directory");
        let root = directory.path().join("audio-recordings");
        let recording_id = "01993a2c-0d40-7000-9000-000000000301";
        let mut stage =
            AudioStageWriter::create(&root, &key(), recording_id, 16_000).expect("stage");
        stage.write_samples(&[0, 1_000, -1_000]).expect("chunk");
        let finished = stage.finish().expect("finish");
        let bytes = fs::read(&finished.path).expect("encrypted staging");
        assert!(!String::from_utf8_lossy(&bytes).contains("\u{3e8}"));
        let mut reader = finished.reader().expect("reader");
        let mut wav = Vec::new();
        reader.read_to_end(&mut wav).expect("wav");
        assert_eq!(&wav[..4], b"RIFF");
        assert_eq!(&wav[8..12], b"WAVE");
        assert_eq!(&wav[44..], &[0, 0, 232, 3, 24, 252]);
        finished.remove().expect("remove");
    }

    #[test]
    fn corrupted_or_wrong_key_stage_fails_closed() {
        let directory = tempfile::tempdir().expect("directory");
        let root = directory.path().join("audio-recordings");
        let mut stage = AudioStageWriter::create(
            &root,
            &key(),
            "01993a2c-0d40-7000-9000-000000000302",
            16_000,
        )
        .expect("stage");
        stage.write_samples(&[1, 2]).expect("chunk");
        let finished = stage.finish().expect("finish");
        let mut corrupt = fs::read(&finished.path).expect("bytes");
        *corrupt.last_mut().expect("cipher") ^= 1;
        fs::write(&finished.path, corrupt).expect("corrupt");
        let mut reader = finished.reader().expect("reader");
        let mut output = Vec::new();
        assert!(reader.read_to_end(&mut output).is_err());

        let mut stage = AudioStageWriter::create(
            &root,
            &key(),
            "01993a2c-0d40-7000-9000-000000000305",
            16_000,
        )
        .expect("second stage");
        stage.write_samples(&[3, 4]).expect("chunk");
        let finished = stage.finish().expect("finish");
        let wrong_key = EncryptionKey::from_bytes(&[8_u8; 32]).expect("wrong key");
        let mut reader = StagingWavReader::open(
            &finished.path,
            &wrong_key,
            &finished.recording_id,
            finished.sample_rate_hz,
            finished.sample_count,
            finished.chunk_count,
            false,
        )
        .expect("reader opens before authentication");
        assert!(reader.read_to_end(&mut output).is_err());
    }

    #[test]
    fn every_partial_stage_record_tail_fails_closed() {
        let directory = tempfile::tempdir().expect("directory");
        let root = directory.path().join("audio-recordings");
        let finished = finalized_stage(&root, "01993a2c-0d40-7000-9000-000000000306");
        let complete = fs::read(&finished.path).expect("stage bytes");
        let record_start = STAGING_HEADER_LEN;
        let cipher_start = record_start + 24 + 4;
        let cipher_end = complete.len();

        // Include the empty tail at each record boundary as well as every
        // partial byte sequence. An EOF after the header, nonce, or length is
        // never a valid logical end while the authenticated sample count says
        // another chunk is required.
        for length in record_start..(record_start + 24) {
            assert_truncated_stage_rejected(&finished, &complete[..length]);
        }
        for length in (record_start + 24)..(record_start + 24 + 4) {
            assert_truncated_stage_rejected(&finished, &complete[..length]);
        }
        for length in cipher_start..cipher_end {
            assert_truncated_stage_rejected(&finished, &complete[..length]);
        }
    }

    fn assert_truncated_stage_rejected(finished: &FinishedStaging, bytes: &[u8]) {
        fs::write(&finished.path, bytes).expect("truncate stage");
        let mut reader = finished.reader().expect("reader");
        let mut wav = Vec::new();
        assert!(reader.read_to_end(&mut wav).is_err());
    }

    #[test]
    fn wav_limits_choose_the_stricter_duration_or_byte_bound() {
        assert_eq!(max_pcm_samples(16_000).expect("bound"), 4_800_000);
        assert_eq!(
            max_pcm_samples(384_000).expect("bound"),
            (MAX_WAV_BYTES - WAV_HEADER_BYTES) / 2
        );
    }

    #[test]
    fn queue_capacity_is_bounded_before_native_stream_construction() {
        assert!(
            usize::try_from(48_000)
                .ok()
                .and_then(|rate| rate.checked_mul(QUEUE_SECONDS))
                .is_some_and(|capacity| (1..=MAX_QUEUE_SAMPLES).contains(&capacity))
        );
        assert!(
            usize::try_from(u32::MAX)
                .ok()
                .and_then(|rate| rate.checked_mul(QUEUE_SECONDS))
                .is_none_or(|capacity| capacity > MAX_QUEUE_SAMPLES)
        );
    }

    #[test]
    fn callback_downmixes_without_allocating_and_stops_on_bounded_queue_overrun() {
        let ring = HeapRb::<i16>::new(2);
        let (mut producer, mut consumer) = ring.split();
        let control = CaptureControl::new();

        push_interleaved(
            &[1_000_i16, -1_000, 20_000, 10_000, 8_000, 8_000],
            2,
            &mut producer,
            &control,
            |sample| sample,
        );

        assert_eq!(consumer.try_pop(), Some(0));
        assert_eq!(consumer.try_pop(), Some(15_000));
        assert_eq!(control.fault.load(Ordering::Acquire), FAULT_QUEUE_OVERRUN);
        assert!(!control.accepting.load(Ordering::Acquire));
        assert_eq!(control.captured_samples.load(Ordering::Acquire), 2);
    }

    #[test]
    fn worker_finalizes_a_nonempty_partial_after_device_failure() {
        let directory = tempfile::tempdir().expect("directory");
        let root = directory.path().join("audio-recordings");
        let stage = AudioStageWriter::create(
            &root,
            &key(),
            "01993a2c-0d40-7000-9000-000000000303",
            16_000,
        )
        .expect("stage");
        let ring = HeapRb::<i16>::new(8);
        let (mut producer, consumer) = ring.split();
        producer.try_push(1_000).expect("sample");
        producer.try_push(-1_000).expect("sample");
        let control = Arc::new(CaptureControl::new());
        control.fail(FAULT_DEVICE);

        let finished = drain_to_stage(consumer, stage, Arc::clone(&control), 16_000)
            .expect("finalized partial");
        assert_eq!(finished.sample_count, 2);
        assert_eq!(
            fault_message(control.fault.load(Ordering::Acquire)),
            Some("Recording stopped because the microphone became unavailable.")
        );
        finished.remove().expect("cleanup");
    }

    #[test]
    fn worker_write_and_sync_failures_stop_acceptance_with_storage_fault() {
        for (recording_id, fail_write, fail_sync, stop_before_drain) in [
            ("01993a2c-0d40-7000-9000-000000000307", true, false, false),
            ("01993a2c-0d40-7000-9000-000000000308", false, true, true),
        ] {
            let directory = tempfile::tempdir().expect("directory");
            let root = directory.path().join("audio-recordings");
            let mut stage =
                AudioStageWriter::create(&root, &key(), recording_id, 16_000).expect("stage");
            stage.test_fail_write = fail_write;
            stage.test_fail_sync = fail_sync;
            let ring = HeapRb::<i16>::new(8);
            let (mut producer, consumer) = ring.split();
            producer.try_push(1_000).expect("sample");
            let control = Arc::new(CaptureControl::new());
            if stop_before_drain {
                control.accepting.store(false, Ordering::Release);
            }

            assert!(matches!(
                drain_to_stage(consumer, stage, Arc::clone(&control), 16_000),
                Err(CaptureError::StorageUnavailable)
            ));
            assert_eq!(control.fault.load(Ordering::Acquire), FAULT_STORAGE);
            assert!(!control.accepting.load(Ordering::Acquire));
        }
    }

    #[test]
    fn finalization_error_preserves_the_known_active_staging_path() {
        let directory = tempfile::tempdir().expect("directory");
        let root = directory.path().join("audio-recordings");
        let stage = AudioStageWriter::create(
            &root,
            &key(),
            "01993a2c-0d40-7000-9000-000000000311",
            16_000,
        )
        .expect("stage");
        let path = stage.path.clone();
        drop(stage);
        assert!(path.exists());

        assert!(matches!(
            AudioRecorder::finalize_worker_result(
                &path,
                Ok(Err(CaptureError::StorageUnavailable)),
                FAULT_STORAGE,
            ),
            Err(CaptureError::AudioStorageFailed)
        ));
        assert!(path.exists());
    }

    #[test]
    fn precommit_save_failure_retains_finalized_stage_for_retry() {
        let directory = tempfile::tempdir().expect("directory");
        let spool_path = directory.path().join("state").join("capture.sqlite3");
        let mut spool = Spool::open(&spool_path, TestKeyProvider::new([31_u8; 32])).expect("spool");
        let stage = finalized_stage(
            &directory.path().join("audio-recordings"),
            "01993a2c-0d40-7000-9000-000000000309",
        );
        let stage_path = stage.path.clone();
        let recorder = recorder_with_finalizing(stage);

        spool.fail_next_attachment_precommit_for_test();
        assert!(matches!(
            recorder.stop_and_save(&mut spool),
            Err(CaptureError::StorageUnavailable)
        ));
        assert!(stage_path.exists());
        assert_eq!(
            recorder.status().expect("status").state,
            AudioRecordingState::Finalizing
        );

        let receipt = recorder
            .stop_and_save(&mut spool)
            .expect("retry saves stage");
        assert_eq!(receipt.state, AudioSaveState::Saved);
        assert!(!stage_path.exists());
        assert_eq!(
            spool
                .get_capture(&receipt.capture_id)
                .expect("capture")
                .text,
            ""
        );
    }

    #[test]
    fn authenticated_finalized_stage_survives_reopen_and_retries_without_orphan_cleanup() {
        let directory = tempfile::tempdir().expect("directory");
        let spool_path = directory.path().join("state").join("capture.sqlite3");
        let provider = TestKeyProvider::new([7_u8; 32]);
        let mut spool = Spool::open(&spool_path, provider.clone()).expect("spool");
        let stage = finalized_stage(
            &spool_path
                .parent()
                .expect("spool parent")
                .join("audio-recordings"),
            "01993a2c-0d40-7000-9000-000000000313",
        );
        let stage_path = stage.path.clone();
        let metadata_path = stage.metadata_path.clone();
        let recorder = recorder_with_finalizing(stage);

        spool.fail_next_attachment_precommit_for_test();
        assert!(matches!(
            recorder.stop_and_save(&mut spool),
            Err(CaptureError::StorageUnavailable)
        ));
        assert!(stage_path.exists());
        assert!(metadata_path.exists());
        drop(recorder);
        drop(spool);

        let mut reopened = Spool::open(&spool_path, provider).expect("reopened spool");
        let recovered = AudioRecorder::default();
        recovered
            .recover_finalized(
                spool_path.parent().expect("spool parent"),
                &key(),
                &mut reopened,
            )
            .expect("recover finalized stage");
        assert_eq!(
            recovered.status().expect("recovered status").state,
            AudioRecordingState::Finalizing
        );
        // The authenticated finalization sidecar blocks the ordinary active
        // crash cleanup path until the user retries or discards it.
        assert!(matches!(
            recovered.start(spool_path.parent().expect("spool parent"), &key()),
            Err(CaptureError::AudioRecordingInProgress)
        ));
        assert!(stage_path.exists());
        assert!(metadata_path.exists());

        let receipt = recovered
            .stop_and_save(&mut reopened)
            .expect("retry recovered voice note");
        assert_eq!(receipt.state, AudioSaveState::Saved);
        assert!(!stage_path.exists());
        assert!(!metadata_path.exists());
        assert!(reopened.get_capture(&receipt.capture_id).is_ok());
    }

    #[test]
    fn recovered_finalized_stage_requires_explicit_discard_to_remove_both_private_artifacts() {
        let directory = tempfile::tempdir().expect("directory");
        let spool_path = directory.path().join("state").join("capture.sqlite3");
        let provider = TestKeyProvider::new([7_u8; 32]);
        let spool = Spool::open(&spool_path, provider.clone()).expect("spool");
        let stage = finalized_stage(
            &spool_path
                .parent()
                .expect("spool parent")
                .join("audio-recordings"),
            "01993a2c-0d40-7000-9000-000000000314",
        );
        let stage_path = stage.path.clone();
        let metadata_path = stage.metadata_path.clone();
        drop(stage);
        drop(spool);

        let mut reopened = Spool::open(&spool_path, provider).expect("reopened spool");
        let recovered = AudioRecorder::default();
        recovered
            .recover_finalized(
                spool_path.parent().expect("spool parent"),
                &key(),
                &mut reopened,
            )
            .expect("recover finalized stage");
        assert_eq!(
            recovered.status().expect("recovered status").state,
            AudioRecordingState::Finalizing
        );
        recovered.cancel().expect("explicit discard");
        assert_eq!(
            recovered.status().expect("discarded status").state,
            AudioRecordingState::Idle
        );
        assert!(!stage_path.exists());
        assert!(!metadata_path.exists());
        assert!(
            reopened
                .list_capture_receipts(5)
                .expect("receipts")
                .is_empty()
        );
    }

    #[test]
    fn hide_is_mediated_until_a_finalized_voice_note_is_saved_or_discarded() {
        let directory = tempfile::tempdir().expect("directory");
        let recorder = recorder_with_finalizing(finalized_stage(
            &directory.path().join("audio-recordings"),
            "01993a2c-0d40-7000-9000-000000000312",
        ));
        let ran = std::cell::Cell::new(false);
        assert_eq!(
            recorder.while_idle(|| {
                ran.set(true);
                Ok(())
            }),
            Err(CaptureError::AudioRecordingInProgress)
        );
        assert!(!ran.get());
        recorder.cancel().expect("discard finalizing stage");
        recorder
            .while_idle(|| {
                ran.set(true);
                Ok(())
            })
            .expect("hide action permitted once idle");
        assert!(ran.get());
    }

    #[test]
    fn postcommit_publication_ambiguity_is_durably_accepted_without_rerecording() {
        let directory = tempfile::tempdir().expect("directory");
        let spool_path = directory.path().join("state").join("capture.sqlite3");
        let mut spool = Spool::open(&spool_path, TestKeyProvider::new([32_u8; 32])).expect("spool");
        spool.fail_next_attachment_publication_for_test();
        spool.fail_attachment_repair_for_test(true);
        let stage = finalized_stage(
            &directory.path().join("audio-recordings"),
            "01993a2c-0d40-7000-9000-000000000310",
        );
        let stage_path = stage.path.clone();
        let recorder = recorder_with_finalizing(stage);

        let receipt = recorder
            .stop_and_save(&mut spool)
            .expect("durably accepted");
        assert_eq!(receipt.state, AudioSaveState::RepairPending);
        assert!(!stage_path.exists());
        assert_eq!(spool.list_capture_receipts(5).expect("receipts").len(), 1);
        assert_eq!(
            recorder.status().expect("status").state,
            AudioRecordingState::Idle
        );

        spool.fail_attachment_repair_for_test(false);
        spool
            .repair_attachment_publication()
            .expect("repair journal");
        let attachment = spool
            .get_capture(&receipt.capture_id)
            .expect("capture")
            .attachment_capture
            .expect("attachment")
            .attachments
            .pop()
            .expect("descriptor");
        let mut upload = spool
            .attachment_upload(&receipt.capture_id, attachment)
            .expect("repaired attachment");
        let mut wav = Vec::new();
        upload.reader.read_to_end(&mut wav).expect("wav bytes");
        assert_eq!(&wav[..4], b"RIFF");
    }

    /// Explicit native acceptance probe. It is ignored in every ordinary test
    /// run and also requires a deliberate environment opt-in so CI, packaging,
    /// and an accidental `--ignored` never activate a microphone.
    #[test]
    #[ignore = "requires an explicitly authorized real microphone capture"]
    fn real_default_microphone_smoke_isolated_to_a_temporary_encrypted_spool() {
        assert_eq!(
            std::env::var("PANDATASK_CAPTURE_RUN_MIC_SMOKE").as_deref(),
            Ok("1"),
            "set PANDATASK_CAPTURE_RUN_MIC_SMOKE=1 only for an authorized native probe"
        );
        let directory = tempfile::tempdir().expect("private disposable root");
        let spool_path = directory.path().join("state").join("capture.sqlite3");
        let mut spool = Spool::open(&spool_path, TestKeyProvider::new([7_u8; 32])).expect("spool");
        let recorder = AudioRecorder::default();
        let parent = spool_path.parent().expect("spool parent");

        recorder
            .start(parent, &key())
            .expect("default microphone must start");
        std::thread::sleep(Duration::from_secs(2));
        let receipt = recorder
            .stop_and_save(&mut spool)
            .expect("microphone capture must finalize durably");
        assert!(
            receipt.duration_ms >= 1_000,
            "capture was unexpectedly short"
        );
        assert_eq!(receipt.state, AudioSaveState::Saved);

        let capture = spool
            .get_capture(&receipt.capture_id)
            .expect("voice capture");
        let descriptor = capture
            .attachment_capture
            .expect("attachment capture")
            .attachments
            .into_iter()
            .next()
            .expect("audio attachment");
        assert_eq!(descriptor.role, AttachmentRole::Audio);
        assert_eq!(descriptor.media_type, "audio/wav");
        let mut upload = spool
            .attachment_upload(&receipt.capture_id, descriptor)
            .expect("decrypt attachment");
        let mut wav = Vec::new();
        upload.reader.read_to_end(&mut wav).expect("WAV bytes");
        assert!(wav.len() > 44);
        assert_eq!(&wav[..4], b"RIFF");
        assert_eq!(
            recorder.status().expect("idle status").state,
            AudioRecordingState::Idle
        );
        assert!(
            fs::read_dir(parent.join("audio-recordings"))
                .expect("audio staging root")
                .next()
                .is_none(),
            "recorder staging must be empty after durable publication"
        );
    }

    #[test]
    fn final_wav_stream_commits_as_an_encrypted_voice_attachment_and_survives_reopen() {
        let directory = tempfile::tempdir().expect("directory");
        let spool_path = directory.path().join("state").join("capture.sqlite3");
        let provider = TestKeyProvider::new([17_u8; 32]);
        let mut spool = Spool::open(&spool_path, provider.clone()).expect("spool");
        let root = directory.path().join("audio-recordings");
        let mut stage = AudioStageWriter::create(
            &root,
            &key(),
            "01993a2c-0d40-7000-9000-000000000304",
            16_000,
        )
        .expect("stage");
        stage
            .write_samples(&[0, 1_000, -1_000, 2_000])
            .expect("samples");
        let finished = stage.finish().expect("finish");

        let receipt = finished
            .save_into(&mut spool, None, None)
            .expect("save voice");
        assert!(!finished.path.exists());
        let capture = spool.get_capture(&receipt.capture_id).expect("capture");
        let attachment = capture.attachment_capture.expect("voice attachment");
        assert_eq!(attachment.kind, CaptureEnvelopeKind::Voice);
        assert_eq!(attachment.attachments.len(), 1);
        assert_eq!(attachment.attachments[0].media_type, "audio/wav");
        assert_eq!(attachment.attachments[0].duration_ms, Some(0));
        assert_eq!(attachment.attachments[0].expected_size, 52);
        drop(spool);

        let database = fs::read(&spool_path).expect("database");
        assert!(!database.windows(4).any(|window| window == b"RIFF"));
        let blobs = directory
            .path()
            .join("state")
            .join("capture-attachments")
            .join("blobs");
        let blob = fs::read(
            fs::read_dir(blobs)
                .expect("blobs")
                .next()
                .expect("blob")
                .expect("entry")
                .path(),
        )
        .expect("blob bytes");
        assert!(!blob.windows(4).any(|window| window == b"RIFF"));

        let reopened = Spool::open(&spool_path, provider).expect("reopen");
        let capture = reopened
            .get_capture(&receipt.capture_id)
            .expect("reopen capture");
        assert_eq!(
            capture.attachment_capture.expect("attachment").attachments[0].expected_size,
            52
        );
    }
}
