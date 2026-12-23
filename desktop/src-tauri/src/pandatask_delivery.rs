//! Pandatask's immutable capture protocol. This module has no legacy pairing authority.
use crate::{
    capture::{
        AttachmentDescriptor, AttachmentRole, CaptureContentFormat, CaptureDestinationKind,
        MAX_CAPTURE_TITLE_CHARS, MAX_CLIENT_NAME_CHARS, SourceObservationMethod,
    },
    key_store::KeyProvider,
    spool::{ConnectionProfile, PendingCaptureDelivery, Spool},
};
use reqwest::{
    Method,
    blocking::{Body, Client, Response},
    redirect::Policy,
};
use serde::{Deserialize, Serialize};
use serde_json::Value;
use sha2::{Digest, Sha256};
use std::{
    collections::{HashMap, HashSet, VecDeque},
    fmt,
    io::{Cursor, Read},
    sync::{
        Arc, Mutex,
        atomic::{AtomicBool, Ordering},
        mpsc,
    },
    thread::{self, JoinHandle},
    time::{Duration, SystemTime, UNIX_EPOCH},
};
use url::Url;
use zeroize::Zeroizing;

const CHUNK_BYTES: u64 = 1_048_576;
const MAX_JSON: usize = 131_072;
const MAX_QUOTED_MANIFEST: usize = 393_216;
const MAX_TIME: i64 = 253_402_300_799_999;
const CREDENTIAL_SERVICE: &str = crate::identity::CREDENTIAL_KEYRING_SERVICE;

/// Errors deliberately carry only fixed, non-sensitive codes and retry durations.
#[derive(Clone, Copy, PartialEq, Eq)]
pub struct DeliveryError {
    code: &'static str,
    retry_seconds: Option<u64>,
}
pub type DeliveryResult<T> = Result<T, DeliveryError>;
impl DeliveryError {
    pub const fn code(&self) -> &'static str {
        self.code
    }
    const fn new(code: &'static str) -> Self {
        Self {
            code,
            retry_seconds: None,
        }
    }
    const fn retry(code: &'static str, seconds: u64) -> Self {
        Self {
            code,
            retry_seconds: Some(seconds),
        }
    }
}
impl fmt::Debug for DeliveryError {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.write_str(self.code)
    }
}
impl fmt::Display for DeliveryError {
    fn fmt(&self, f: &mut fmt::Formatter<'_>) -> fmt::Result {
        f.write_str(self.code)
    }
}
impl std::error::Error for DeliveryError {}
fn storage<T>(_: T) -> DeliveryError {
    DeliveryError::new("storage_unavailable")
}
fn unreadable<T>(_: T) -> DeliveryError {
    DeliveryError::new("local_capture_unreadable")
}
fn invalid<T>(_: T) -> DeliveryError {
    DeliveryError::retry("invalid_response", 30)
}
fn network<T>(_: T) -> DeliveryError {
    DeliveryError::retry("network_unavailable", 30)
}

pub trait AppPasswordProvider: Send + Sync + 'static {
    fn load(&self, profile_id: &str) -> DeliveryResult<Option<Zeroizing<String>>>;
    fn store(&self, profile_id: &str, password: &str) -> DeliveryResult<()>;
    fn delete(&self, profile_id: &str) -> DeliveryResult<()>;
}
#[derive(Default)]
pub struct SystemAppPasswordProvider;
impl SystemAppPasswordProvider {
    fn entry(&self, id: &str) -> DeliveryResult<keyring::Entry> {
        if !canonical_uuid(id) {
            return Err(DeliveryError::new("credential_unavailable"));
        }
        keyring::Entry::new(CREDENTIAL_SERVICE, id)
            .map_err(|_| DeliveryError::new("credential_unavailable"))
    }
}
impl AppPasswordProvider for SystemAppPasswordProvider {
    fn load(&self, id: &str) -> DeliveryResult<Option<Zeroizing<String>>> {
        match self.entry(id)?.get_password() {
            Ok(secret) => Ok(Some(Zeroizing::new(secret))),
            Err(keyring::Error::NoEntry) => Ok(None),
            Err(_) => Err(DeliveryError::new("credential_unavailable")),
        }
    }
    fn store(&self, id: &str, password: &str) -> DeliveryResult<()> {
        self.entry(id)?
            .set_password(password)
            .map_err(|_| DeliveryError::new("credential_unavailable"))
    }
    fn delete(&self, id: &str) -> DeliveryResult<()> {
        match self.entry(id)?.delete_credential() {
            Ok(()) | Err(keyring::Error::NoEntry) => Ok(()),
            Err(_) => Err(DeliveryError::new("credential_unavailable")),
        }
    }
}

trait DeliveryDriver: Send + Sync {
    fn accepted_note_url(&self, capture_id: &str) -> DeliveryResult<Url>;
    fn connect(
        &self,
        root: &str,
        username: &str,
        password: Zeroizing<String>,
    ) -> DeliveryResult<ConnectionProfile>;
    fn deliver(&self, stopped: &AtomicBool, attempts: &mut RetryAttempts) -> DeliveryResult<bool>;
}

/// Bounded per-capture retry counts in first-failure order. When the bound
/// is reached the oldest entry is evicted instead of clearing every count,
/// so unrelated captures keep their backoff.
pub(crate) const MAX_TRACKED_ATTEMPTS: usize = 1024;

#[derive(Default)]
pub(crate) struct RetryAttempts {
    counts: HashMap<String, u32>,
    order: VecDeque<String>,
}

impl RetryAttempts {
    pub(crate) fn new() -> Self {
        Self::default()
    }

    /// Record a failure and return the count before this failure.
    pub(crate) fn record_failure(&mut self, capture_id: &str) -> u32 {
        if !self.counts.contains_key(capture_id) {
            while self.counts.len() >= MAX_TRACKED_ATTEMPTS {
                let Some(oldest) = self.order.pop_front() else {
                    break;
                };
                self.counts.remove(&oldest);
            }
            self.order.push_back(capture_id.to_owned());
        }
        let count = self.counts.entry(capture_id.to_owned()).or_insert(0);
        let previous = *count;
        *count = count.saturating_add(1);
        previous
    }

    pub(crate) fn remove(&mut self, capture_id: &str) {
        self.counts.remove(capture_id);
    }
}
struct Driver<K: KeyProvider, P: AppPasswordProvider> {
    spool: Arc<Mutex<Spool<K>>>,
    passwords: P,
    client: DeliveryResult<Client>,
}
/// Local-only mode allocates no worker, HTTP client, or credential provider.
pub struct CaptureDeliveryController {
    driver: Option<Arc<dyn DeliveryDriver>>,
    stopped: Arc<AtomicBool>,
    wake_sender: Option<mpsc::SyncSender<()>>,
    worker: Mutex<Option<JoinHandle<()>>>,
}
impl CaptureDeliveryController {
    pub fn local_only() -> Self {
        Self {
            driver: None,
            stopped: Arc::new(AtomicBool::new(true)),
            wake_sender: None,
            worker: Mutex::new(None),
        }
    }
    pub fn start<K: KeyProvider, P: AppPasswordProvider>(
        spool: Arc<Mutex<Spool<K>>>,
        passwords: P,
    ) -> Self {
        let driver: Arc<dyn DeliveryDriver> = Arc::new(Driver {
            spool,
            passwords,
            client: client(),
        });
        let stopped = Arc::new(AtomicBool::new(false));
        let (tx, rx) = mpsc::sync_channel(1);
        let worker_driver = Arc::clone(&driver);
        let worker_stopped = Arc::clone(&stopped);
        let worker = thread::Builder::new()
            .name("pandatask-capture-delivery".into())
            .spawn(move || {
                let mut attempts = RetryAttempts::new();
                while !worker_stopped.load(Ordering::Acquire) {
                    for _ in 0..8 {
                        if worker_stopped.load(Ordering::Acquire) {
                            break;
                        }
                        match worker_driver.deliver(&worker_stopped, &mut attempts) {
                            Ok(true) => {}
                            _ => break,
                        }
                    }
                    // Poll persisted retry deadlines without spinning. A wake handles new captures.
                    if rx.recv_timeout(Duration::from_secs(1)).is_err()
                        && worker_stopped.load(Ordering::Acquire)
                    {
                        break;
                    }
                }
            })
            .ok();
        if worker.is_none() {
            stopped.store(true, Ordering::Release);
        }
        Self {
            driver: Some(driver),
            stopped,
            wake_sender: Some(tx),
            worker: Mutex::new(worker),
        }
    }
    pub fn connect(
        &self,
        rest_root: &str,
        username: &str,
        password: Zeroizing<String>,
    ) -> DeliveryResult<ConnectionProfile> {
        self.driver
            .as_ref()
            .ok_or(DeliveryError::new("transport_unavailable"))?
            .connect(rest_root, username, password)
    }
    /// Resolve an accepted receipt through its original authenticated destination.
    /// Callers keep this URL native and decide how to open it.
    pub fn accepted_note_url(&self, capture_id: &str) -> DeliveryResult<Url> {
        self.driver
            .as_ref()
            .ok_or(DeliveryError::new("transport_unavailable"))?
            .accepted_note_url(capture_id)
    }
    pub fn wake(&self) {
        if let Some(tx) = &self.wake_sender {
            let _ = tx.try_send(());
        }
    }
    pub fn stop(&self) {
        self.stopped.store(true, Ordering::Release);
        self.wake();
        if let Ok(mut worker) = self.worker.lock()
            && let Some(handle) = worker.take()
        {
            let _ = handle.join();
        }
    }

    /// Signal stop and abandon the worker thread without joining it. The
    /// quit path uses this so an in-flight request (up to the 30-second
    /// client timeout) cannot delay exit; the process is about to end and
    /// an interrupted delivery reconciles by capture ID on the next start.
    pub fn stop_without_waiting(&self) {
        self.stopped.store(true, Ordering::Release);
        self.wake();
        if let Ok(mut worker) = self.worker.lock() {
            // Dropping the handle detaches the thread.
            let _ = worker.take();
        }
    }
}
impl Drop for CaptureDeliveryController {
    fn drop(&mut self) {
        self.stop();
    }
}
fn client() -> DeliveryResult<Client> {
    Client::builder()
        .redirect(Policy::none())
        .connect_timeout(Duration::from_secs(5))
        .timeout(Duration::from_secs(30))
        .user_agent(format!("PandataskCapture{}", env!("CARGO_PKG_VERSION")))
        .build()
        .map_err(|_| DeliveryError::new("transport_unavailable"))
}
fn canonical_uuid(value: &str) -> bool {
    uuid::Uuid::parse_str(value).is_ok_and(|id| id.to_string() == value)
}
fn canonical_root(input: &str) -> DeliveryResult<Url> {
    if input.chars().any(char::is_control)
        || input.trim() != input
        || input.split_once("://").is_some_and(|(_, tail)| {
            tail.split(['/', '?', '#'])
                .next()
                .is_some_and(|s| s.contains('@'))
        })
    {
        return Err(DeliveryError::new("invalid_destination"));
    }
    let mut root = Url::parse(input).map_err(|_| DeliveryError::new("invalid_destination"))?;
    let secure = root.scheme() == "https";
    #[cfg(test)]
    let secure = secure
        || (root.scheme() == "http"
            && root.port().is_some()
            && match root.host() {
                Some(url::Host::Ipv4(ip)) => ip.is_loopback(),
                Some(url::Host::Ipv6(ip)) => ip.is_loopback(),
                _ => false,
            });
    if !secure
        || root.host_str().is_none()
        || !root.username().is_empty()
        || root.password().is_some()
        || root.query().is_some()
        || root.fragment().is_some()
        || !root
            .path()
            .trim_end_matches('/')
            .ends_with("/wp-json/pandatask/v1")
    {
        return Err(DeliveryError::new("invalid_destination"));
    }
    root.set_path(&format!("{}/", root.path().trim_end_matches('/')));
    Ok(root)
}

fn request(
    client: &Client,
    method: Method,
    url: Url,
    credentials: (&str, &str),
    body: Option<&[u8]>,
    digest: Option<(&str, &str)>,
    content_type: &str,
) -> DeliveryResult<Response> {
    let mut request = client
        .request(method, url)
        .basic_auth(credentials.0, Some(credentials.1));
    if let Some(body) = body {
        request = request
            .header(reqwest::header::CONTENT_TYPE, content_type)
            .body(Body::sized(
                Cursor::new(Zeroizing::new(body.to_vec())),
                body.len() as u64,
            ));
    }
    if let Some((name, value)) = digest {
        request = request.header(name, value);
    }
    request.send().map_err(network)
}
fn read_response(mut response: Response) -> DeliveryResult<(u16, Zeroizing<Vec<u8>>, Option<u64>)> {
    let status = response.status().as_u16();
    let retry = response
        .headers()
        .get(reqwest::header::RETRY_AFTER)
        .and_then(|v| v.to_str().ok())
        .and_then(|v| {
            v.parse::<u64>().ok().or_else(|| {
                httpdate::parse_http_date(v)
                    .ok()
                    .and_then(|date| date.duration_since(SystemTime::now()).ok())
                    .map(|d| d.as_secs())
            })
        })
        .map(|seconds| seconds.clamp(1, 3600));
    // Error status is authoritative even if its optional body is absent or oversized.
    // Only a bounded 409 body is needed to distinguish a Note-version conflict.
    let success = (200..300).contains(&status);
    if !success && status != 409 {
        return Ok((status, Zeroizing::new(Vec::new()), retry));
    }
    if response
        .content_length()
        .is_some_and(|n| n > MAX_JSON as u64)
    {
        return if success {
            Err(invalid(()))
        } else {
            Ok((status, Zeroizing::new(Vec::new()), retry))
        };
    }
    let mut bytes = Zeroizing::new(Vec::new());
    if let Err(error) = (&mut response)
        .take(MAX_JSON as u64 + 1)
        .read_to_end(&mut bytes)
    {
        return if success {
            Err(network(error))
        } else {
            Ok((status, Zeroizing::new(Vec::new()), retry))
        };
    }
    if bytes.len() > MAX_JSON {
        return if success {
            Err(invalid(()))
        } else {
            Ok((status, Zeroizing::new(Vec::new()), retry))
        };
    }
    Ok((status, bytes, retry))
}
fn http_error(status: u16, bytes: &[u8], retry: Option<u64>) -> DeliveryError {
    match status {
        401 | 403 => DeliveryError::new("authentication_required"),
        409 => {
            let code = serde_json::from_slice::<serde_json::Value>(bytes)
                .ok()
                .and_then(|v| v.get("code").and_then(|s| s.as_str()).map(str::to_owned));
            if code
                .as_deref()
                .is_some_and(|s| s.contains("note") || s.contains("version"))
            {
                DeliveryError::new("note_conflict")
            } else {
                DeliveryError::new("manifest_conflict")
            }
        }
        410 => DeliveryError::new("target_purged"),
        413 => DeliveryError::new("permanent_oversize"),
        426 => DeliveryError::new("upgrade_required"),
        429 => DeliveryError::retry("rate_limited", retry.unwrap_or(60)),
        500..=599 => DeliveryError::retry("server_unavailable", 30),
        300..=399 => DeliveryError::new("redirect_refused"),
        400 | 416 => DeliveryError::new("unsupported_media"),
        // Any other 4xx rejects this exact request. Retrying the identical
        // bytes every 30 seconds cannot succeed, so make it terminal; a
        // manual retry can requeue it if the server later changes.
        400..=499 => DeliveryError::new("request_rejected"),
        _ => invalid(()),
    }
}
fn get_json(
    client: &Client,
    url: Url,
    username: &str,
    password: &str,
    capabilities: bool,
) -> DeliveryResult<serde_json::Value> {
    let (status, bytes, retry) = read_response(request(
        client,
        Method::GET,
        url,
        (username, password),
        None,
        None,
        "application/json",
    )?)?;
    if capabilities && matches!(status, 404 | 426) {
        return Err(DeliveryError::new("upgrade_required"));
    }
    if !(200..300).contains(&status) {
        return Err(http_error(status, &bytes, retry));
    }
    serde_json::from_slice(&bytes).map_err(invalid)
}
#[derive(Clone, Copy)]
struct VerifiedActor {
    actor: u64,
    capture_client_names: bool,
    capture_markdown: bool,
}

fn verify_actor(
    client: &Client,
    root: &Url,
    username: &str,
    password: &str,
    expected: Option<u64>,
    stopped: Option<&AtomicBool>,
    required: SourceFeatures,
) -> DeliveryResult<VerifiedActor> {
    let me = get_json(
        client,
        root.join("../../wp/v2/users/me").map_err(invalid)?,
        username,
        password,
        false,
    )?;
    let actor = me
        .get("id")
        .and_then(|id| id.as_u64())
        .filter(|id| *id > 0)
        .ok_or_else(|| invalid(()))?;
    if expected.is_some_and(|id| id != actor) {
        return Err(DeliveryError::new("actor_mismatch"));
    }
    if stopped.is_some_and(|flag| flag.load(Ordering::Acquire)) {
        return Err(DeliveryError::retry("transport_unavailable", 1));
    }
    let caps = get_json(
        client,
        root.join("capture-capabilities").map_err(invalid)?,
        username,
        password,
        true,
    )?;
    let capability_actor = caps
        .get("actor_user_id")
        .and_then(|id| id.as_u64())
        .filter(|id| *id > 0)
        .ok_or(DeliveryError::new("upgrade_required"))?;
    if capability_actor != actor {
        return Err(DeliveryError::new("actor_mismatch"));
    }
    let limits = [
        ("protocol_version", 1),
        ("observation_version", 1),
        ("chunk_bytes", CHUNK_BYTES),
        ("max_manifest_bytes", MAX_JSON as u64),
        ("max_text_bytes", 65536),
        ("max_assets", 20),
        ("max_media_bytes", 536870912),
        ("max_image_bytes", 5242880),
        ("max_image_edge", 8192),
        ("max_image_pixels", 32000000),
        ("max_audio_bytes", 125829120),
        ("max_audio_duration_ms", 300000),
        ("min_audio_sample_rate", 8000),
        ("max_audio_sample_rate", 192000),
        ("audio_channels", 1),
        ("max_note_content_characters", 200000),
    ];
    if limits
        .iter()
        .any(|(key, value)| caps.get(key).and_then(|v| v.as_u64()) != Some(*value))
        || ["text", "selection", "audio", "screenshot", "annotation"]
            .iter()
            .any(|kind| {
                !caps
                    .get("kinds")
                    .and_then(|v| v.as_array())
                    .is_some_and(|a| a.iter().any(|v| v.as_str() == Some(kind)))
            })
    {
        return Err(DeliveryError::new("upgrade_required"));
    }
    verify_source_features(&caps, required)?;
    Ok(VerifiedActor {
        actor,
        capture_client_names: caps.get("capture_client_names").and_then(Value::as_bool)
            == Some(true),
        capture_markdown: caps.get("capture_markdown").and_then(Value::as_bool) == Some(true),
    })
}

#[derive(Default)]
struct SourceFeatures {
    excerpts: bool,
    primary: bool,
    title: bool,
    task_kind: Option<String>,
    client_name: bool,
    content_format: bool,
}

impl SourceFeatures {
    fn from_observation(observation: Option<&Observation>) -> Self {
        Self {
            excerpts: observation.is_some_and(|o| o.excerpt.is_some()),
            primary: observation.is_some_and(|o| o.method == "primary"),
            title: false,
            task_kind: None,
            client_name: false,
            content_format: false,
        }
    }
}

fn verify_source_features(caps: &Value, required: SourceFeatures) -> DeliveryResult<()> {
    if (required.excerpts
        && (caps.get("source_excerpts").and_then(Value::as_bool) != Some(true)
            || caps
                .get("max_quoted_manifest_bytes")
                .and_then(Value::as_u64)
                != Some(MAX_QUOTED_MANIFEST as u64)))
        || (required.primary && caps.get("primary_context").and_then(Value::as_bool) != Some(true))
        || (required.title && caps.get("capture_titles").and_then(Value::as_bool) != Some(true))
        || (required.client_name
            && caps.get("capture_client_names").and_then(Value::as_bool) != Some(true))
        || (required.content_format
            && caps.get("capture_markdown").and_then(Value::as_bool) != Some(true))
    {
        return Err(DeliveryError::new("upgrade_required"));
    }
    if let Some(kind) = required.task_kind.as_deref()
        && !caps
            .get("capture_task_kinds")
            .and_then(Value::as_array)
            .is_some_and(|kinds| kinds.iter().any(|value| value.as_str() == Some(kind)))
    {
        return Err(DeliveryError::new("upgrade_required"));
    }
    Ok(())
}

/// The spool permits the larger byte bound only after validating the typed wire shape.
pub(crate) fn is_quoted_manifest(bytes: &[u8]) -> bool {
    serde_json::from_slice::<Manifest>(bytes).is_ok_and(|manifest| {
        validate_manifest(&manifest).is_ok()
            && manifest
                .observation
                .as_ref()
                .is_some_and(|o| o.excerpt.is_some())
    })
}

fn verified_item_link(root: &Url, response: &Value, object: &str) -> DeliveryResult<Url> {
    verified_note_link(
        root,
        response
            .get(object)
            .and_then(|item| item.get("frontend_url"))
            .and_then(Value::as_str),
    )
}

fn verified_note_link(root: &Url, value: Option<&str>) -> DeliveryResult<Url> {
    let unavailable = || DeliveryError::new("note_link_unavailable");
    let value = value
        .filter(|value| !value.is_empty())
        .ok_or_else(unavailable)?;
    if value.trim() != value
        || value.chars().any(char::is_control)
        || value.split_once("://").is_some_and(|(_, tail)| {
            tail.split(['/', '?', '#'])
                .next()
                .is_some_and(|authority| authority.contains('@'))
        })
    {
        return Err(unavailable());
    }
    let link = Url::parse(value).map_err(|_| unavailable())?;
    if link.scheme() != "https"
        || !link.username().is_empty()
        || link.password().is_some()
        || link.origin() != root.origin()
    {
        return Err(unavailable());
    }
    Ok(link)
}

#[derive(Clone, Serialize, Deserialize)]
#[serde(deny_unknown_fields)]
struct Manifest {
    protocol_version: u8,
    capture_id: String,
    kind: String,
    created_at_ms: i64,
    text: String,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    title: Option<String>,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    destination: Option<CaptureDestinationKind>,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    client_name: Option<String>,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    content_format: Option<CaptureContentFormat>,
    observation: Option<Observation>,
    parent_capture_id: Option<String>,
    parent_note_version: Option<u64>,
    assets: Vec<Asset>,
}
#[derive(Clone, Serialize, Deserialize)]
#[serde(deny_unknown_fields)]
struct Observation {
    version: u8,
    method: String,
    observed_at_ms: i64,
    producer: String,
    producer_version: String,
    application: Option<String>,
    window: Option<String>,
    document_title: Option<String>,
    document_uri: Option<String>,
    file_locator: Option<String>,
    #[serde(default, skip_serializing_if = "Option::is_none")]
    excerpt: Option<String>,
}
#[derive(Clone, Serialize, Deserialize)]
#[serde(deny_unknown_fields)]
struct Asset {
    asset_id: String,
    kind: String,
    mime_type: String,
    filename: String,
    byte_length: u64,
    sha256: String,
    width: Option<u32>,
    height: Option<u32>,
    duration_ms: Option<u64>,
    sample_rate: Option<u32>,
    channels: Option<u16>,
}
#[derive(Clone, Copy, Default)]
enum ReceiptTaskId {
    #[default]
    Absent,
    Null,
    Id(u64),
}

impl<'de> Deserialize<'de> for ReceiptTaskId {
    fn deserialize<D>(deserializer: D) -> Result<Self, D::Error>
    where
        D: serde::Deserializer<'de>,
    {
        Ok(match Option::<u64>::deserialize(deserializer)? {
            Some(id) => Self::Id(id),
            None => Self::Null,
        })
    }
}

#[derive(Deserialize)]
#[serde(deny_unknown_fields)]
struct Receipt {
    protocol_version: u8,
    capture_id: String,
    request_digest: String,
    state: String,
    note_id: Option<u64>,
    note_version: Option<u64>,
    #[serde(default)]
    task_id: ReceiptTaskId,
    missing_chunks: Vec<MissingChunks>,
    replayed: bool,
}
#[derive(Deserialize)]
#[serde(deny_unknown_fields)]
struct MissingChunks {
    asset_id: String,
    indices: Vec<u64>,
}
impl Receipt {
    fn validate(&self, manifest: &Manifest, digest: &str) -> DeliveryResult<()> {
        let _ = self.replayed;
        if self.protocol_version != 1
            || self.capture_id != manifest.capture_id
            || self.request_digest != digest
        {
            return Err(invalid(()));
        }
        let is_task = manifest.destination.is_some();
        if is_task == matches!(self.task_id, ReceiptTaskId::Absent) {
            return Err(invalid(()));
        }
        let task_id = match self.task_id {
            ReceiptTaskId::Absent | ReceiptTaskId::Null => None,
            ReceiptTaskId::Id(id) if id > 0 => Some(id),
            ReceiptTaskId::Id(_) => return Err(invalid(())),
        };
        match self.state.as_str() {
            "committed" => {
                if !self.missing_chunks.is_empty() {
                    return Err(invalid(()));
                }
                if is_task && manifest.kind == "screenshot" {
                    if !self.note_id.is_some_and(|id| id > 0)
                        || !self.note_version.is_some_and(|version| version > 0)
                        || task_id.is_none()
                    {
                        return Err(invalid(()));
                    }
                } else if is_task {
                    if self.note_id.is_some() || self.note_version.is_some() || task_id.is_none() {
                        return Err(invalid(()));
                    }
                } else if !self.note_id.is_some_and(|id| id > 0)
                    || !self.note_version.is_some_and(|version| version > 0)
                {
                    return Err(invalid(()));
                }
            }
            "uploading" | "expired" => {
                if self.note_id.is_some()
                    || self.note_version.is_some()
                    || (is_task && !matches!(self.task_id, ReceiptTaskId::Null))
                {
                    return Err(invalid(()));
                }
            }
            "purged" => {
                if self.note_id.is_some() != self.note_version.is_some()
                    || self.note_id == Some(0)
                    || self.note_version == Some(0)
                {
                    return Err(invalid(()));
                }
            }
            _ => return Err(invalid(())),
        }
        if self.state != "uploading" && !self.missing_chunks.is_empty() {
            return Err(invalid(()));
        }
        let mut seen_assets = HashSet::new();
        for missing in &self.missing_chunks {
            if !seen_assets.insert(&missing.asset_id) {
                return Err(invalid(()));
            }
            let asset = manifest
                .assets
                .iter()
                .find(|a| a.asset_id == missing.asset_id)
                .ok_or_else(|| invalid(()))?;
            let count = asset.byte_length.div_ceil(CHUNK_BYTES);
            if missing.indices.len() as u64 > count
                || missing.indices.windows(2).any(|pair| pair[0] >= pair[1])
                || missing.indices.iter().any(|i| *i >= count)
            {
                return Err(invalid(()));
            }
        }
        Ok(())
    }
}

struct CaptureSession<'a> {
    client: &'a Client,
    profile: &'a ConnectionProfile,
    password: &'a str,
    manifest: &'a Manifest,
    digest: &'a str,
}
impl CaptureSession<'_> {
    fn request(
        &self,
        method: Method,
        url: Url,
        body: Option<&[u8]>,
        header: Option<(&str, &str)>,
    ) -> DeliveryResult<Option<Receipt>> {
        let (status, bytes, retry) = read_response(request(
            self.client,
            method.clone(),
            url,
            (&self.profile.username, self.password),
            body,
            header,
            if method == Method::PUT {
                "application/octet-stream"
            } else {
                "application/json"
            },
        )?)?;
        if status == 404 && method == Method::GET {
            return Ok(None);
        }
        if !(200..300).contains(&status) {
            return Err(http_error(status, &bytes, retry));
        }
        let receipt: Receipt = serde_json::from_slice(&bytes).map_err(invalid)?;
        receipt.validate(self.manifest, self.digest)?;
        Ok(Some(receipt))
    }
}

fn now_ms() -> DeliveryResult<i64> {
    i64::try_from(
        SystemTime::now()
            .duration_since(UNIX_EPOCH)
            .map_err(storage)?
            .as_millis(),
    )
    .map_err(storage)
}

fn observation(pending: &PendingCaptureDelivery) -> Option<Observation> {
    let mut observation = Observation {
        version: 1,
        method: "legacy_import".into(),
        observed_at_ms: pending.capture.receipt.created_at_ms,
        producer: "pandatask-capture".into(),
        producer_version: env!("CARGO_PKG_VERSION").into(),
        application: None,
        window: None,
        document_title: None,
        document_uri: None,
        file_locator: None,
        excerpt: None,
    };
    if let Some(source) = &pending.capture.source_observation {
        let source = &source.source;
        observation.observed_at_ms = source.observed_at_ms;
        let current = source.producer.identity == "pandatask-capture";
        if current {
            observation.producer_version = source.producer.version.clone();
        }
        let paste = current
            && matches!(
                source.method,
                SourceObservationMethod::DesktopClipboard
                    | SourceObservationMethod::DesktopEditorPaste
            );
        if paste {
            observation.method = "paste".into();
        } else {
            if current {
                observation.method =
                    if source.method == SourceObservationMethod::DesktopPrimarySelection {
                        "primary"
                    } else {
                        "accessibility"
                    }
                    .into();
            }
            if current
                && matches!(
                    source.method,
                    SourceObservationMethod::DesktopAccessibilitySelection
                        | SourceObservationMethod::DesktopPrimarySelection
                )
            {
                observation.excerpt = source.quote.as_ref().map(|q| q.exact.clone());
            }
            observation.application = source.application.clone();
            observation.window = source.window.clone();
            observation.document_title = source.title.clone();
            observation.document_uri = source.url.clone();
            observation.file_locator = source.file_locator.clone();
        }
        Some(observation)
    } else if let Some(browser) = &pending.capture.browser_selection {
        observation.document_title = browser.title.clone();
        observation.document_uri = browser.page_url.clone();
        Some(observation)
    } else {
        None
    }
}
fn valid_plain(value: &str, limit: usize) -> bool {
    value.len() <= limit && !value.contains('\0')
}
fn valid_label(value: &str, max_chars: usize) -> bool {
    !value.trim().is_empty()
        && value.chars().count() <= max_chars
        && !value
            .chars()
            .any(|character| character.is_control() || matches!(character, '\u{2028}' | '\u{2029}'))
}
fn validate_manifest(manifest: &Manifest) -> DeliveryResult<()> {
    if manifest.protocol_version != 1
        || !canonical_uuid(&manifest.capture_id)
        || !(0..=MAX_TIME).contains(&manifest.created_at_ms)
        || !valid_plain(&manifest.text, 65536)
        || manifest
            .title
            .as_deref()
            .is_some_and(|title| !valid_label(title, MAX_CAPTURE_TITLE_CHARS))
        || manifest
            .client_name
            .as_deref()
            .is_some_and(|name| !valid_label(name, MAX_CLIENT_NAME_CHARS))
    {
        return Err(DeliveryError::new("unsupported_capture"));
    }
    if manifest.content_format.is_some() && manifest.text.trim().is_empty() {
        return Err(DeliveryError::new("unsupported_capture"));
    }
    if manifest.kind == "annotation"
        && (manifest.title.is_some()
            || manifest.destination.is_some()
            || manifest.client_name.is_some()
            || manifest.content_format.is_some())
    {
        return Err(DeliveryError::new("unsupported_capture"));
    }
    if manifest.destination.is_some()
        && (manifest.kind == "annotation"
            || manifest.kind == "audio"
            || (manifest.title.is_none() && manifest.text.trim().is_empty()))
    {
        return Err(DeliveryError::new("unsupported_capture"));
    }
    if let Some(o) = &manifest.observation {
        if o.version != 1
            || !(0..=MAX_TIME).contains(&o.observed_at_ms)
            || o.producer != "pandatask-capture"
            || o.producer_version.is_empty()
            || !valid_plain(&o.producer_version, 128)
            || !["paste", "accessibility", "primary", "legacy_import"].contains(&o.method.as_str())
            || [&o.application, &o.window, &o.document_title]
                .iter()
                .any(|v| v.as_ref().is_some_and(|s| !valid_plain(s, 1024)))
            || [&o.document_uri, &o.file_locator]
                .iter()
                .any(|v| v.as_ref().is_some_and(|s| !valid_plain(s, 2048)))
        {
            return Err(DeliveryError::new("unsupported_capture"));
        }
        if o.excerpt.as_ref().is_some_and(|excerpt| {
            !["accessibility", "primary"].contains(&o.method.as_str())
                || !valid_plain(excerpt, 65536)
                || excerpt.trim().is_empty()
        }) || (o.method == "primary" && o.excerpt.is_none())
        {
            return Err(DeliveryError::new("unsupported_capture"));
        }
        if o.method == "paste"
            && [
                &o.application,
                &o.window,
                &o.document_title,
                &o.document_uri,
                &o.file_locator,
            ]
            .iter()
            .any(|v| v.is_some())
        {
            return Err(unreadable(()));
        }
        if let Some(uri) = &o.document_uri {
            let uri = Url::parse(uri).map_err(|_| DeliveryError::new("unsupported_capture"))?;
            if !["https", "http", "file"].contains(&uri.scheme()) {
                return Err(DeliveryError::new("unsupported_capture"));
            }
        }
    }
    if manifest.kind == "annotation" {
        if !manifest
            .parent_capture_id
            .as_deref()
            .is_some_and(canonical_uuid)
            || manifest.parent_capture_id.as_deref() == Some(&manifest.capture_id)
            || !manifest
                .parent_note_version
                .is_some_and(|v| v > 0 && v <= 9_007_199_254_740_991)
            || manifest.assets.len() > 1
            || manifest.assets.iter().any(|a| a.kind != "audio")
            || (manifest.text.trim().is_empty() && manifest.assets.is_empty())
        {
            return Err(unreadable(()));
        }
    } else if manifest.parent_capture_id.is_some() || manifest.parent_note_version.is_some() {
        return Err(unreadable(()));
    }
    match manifest.kind.as_str() {
        "text" | "selection" if !manifest.text.trim().is_empty() && manifest.assets.is_empty() => {}
        "audio" | "screenshot"
            if manifest.assets.len() == 1 && manifest.assets[0].kind == manifest.kind => {}
        "annotation" => {}
        _ => return Err(DeliveryError::new("unsupported_capture")),
    }
    let mut seen = HashSet::new();
    for asset in &manifest.assets {
        if !canonical_uuid(&asset.asset_id)
            || !seen.insert(&asset.asset_id)
            || asset.byte_length == 0
            || asset.sha256.len() != 64
            || !asset
                .sha256
                .bytes()
                .all(|b| b.is_ascii_digit() || (b'a'..=b'f').contains(&b))
            || asset.filename.is_empty()
            || !valid_plain(&asset.filename, 255)
        {
            return Err(unreadable(()));
        }
        match asset.kind.as_str() {
            "audio" => {
                if asset.byte_length > 125_829_120 || asset.duration_ms.is_some_and(|d| d > 300_000)
                {
                    return Err(DeliveryError::new("permanent_oversize"));
                }
                if asset.mime_type != "audio/wav"
                    || asset.width.is_some()
                    || asset.height.is_some()
                    || asset.channels != Some(1)
                    || !asset
                        .sample_rate
                        .is_some_and(|s| (8000..=192000).contains(&s))
                    || asset.duration_ms.is_none()
                {
                    return Err(DeliveryError::new("unsupported_media"));
                }
            }
            "screenshot" => {
                if asset.byte_length > 5_242_880
                    || asset.width.is_some_and(|w| w > 8192)
                    || asset.height.is_some_and(|h| h > 8192)
                    || u64::from(asset.width.unwrap_or(0)) * u64::from(asset.height.unwrap_or(0))
                        > 32_000_000
                {
                    return Err(DeliveryError::new("permanent_oversize"));
                }
                if !["image/png", "image/jpeg", "image/webp"].contains(&asset.mime_type.as_str())
                    || !asset.width.is_some_and(|w| w > 0)
                    || !asset.height.is_some_and(|h| h > 0)
                    || asset.duration_ms.is_some()
                    || asset.sample_rate.is_some()
                    || asset.channels.is_some()
                {
                    return Err(DeliveryError::new("unsupported_media"));
                }
            }
            _ => return Err(DeliveryError::new("unsupported_media")),
        }
    }
    Ok(())
}
fn wav_metadata(header: &[u8; 44], size: u64) -> DeliveryResult<(u32, u64)> {
    let u32_at = |index: usize| {
        u32::from_le_bytes(
            header[index..index + 4]
                .try_into()
                .expect("fixed WAV field"),
        )
    };
    let rate = u32_at(24);
    let data = u64::from(u32_at(40));
    if &header[0..4] != b"RIFF"
        || &header[8..16] != b"WAVEfmt "
        || u32_at(16) != 16
        || header[20..24] != [1, 0, 1, 0]
        || header[32..36] != [2, 0, 16, 0]
        || &header[36..40] != b"data"
        || data + 44 != size
        || u64::from(u32_at(4)) + 8 != size
        || data % 2 != 0
        || !(8000..=192000).contains(&rate)
        || u32_at(28) != rate * 2
    {
        return Err(DeliveryError::new("unsupported_media"));
    }
    Ok((rate, data / 2 * 1000 / u64::from(rate)))
}
fn pending_manifest_kind(pending: &PendingCaptureDelivery) -> DeliveryResult<&'static str> {
    if pending.parent_capture_id.is_some() {
        return Ok("annotation");
    }
    if let Some(attachment) = &pending.capture.attachment_capture {
        if attachment.attachments.len() > 1 {
            return Err(DeliveryError::new("unsupported_media"));
        }
        if let Some(descriptor) = attachment.attachments.first() {
            return match descriptor.role {
                AttachmentRole::Audio => Ok("audio"),
                AttachmentRole::Screenshot => Ok("screenshot"),
                _ => Err(DeliveryError::new("unsupported_media")),
            };
        }
    }
    let observation = observation(pending);
    Ok(
        if observation.as_ref().is_some_and(|o| o.method != "paste") {
            "selection"
        } else {
            "text"
        },
    )
}

impl<K: KeyProvider, P: AppPasswordProvider> Driver<K, P> {
    #[cfg(test)]
    fn build_manifest(&self, pending: &PendingCaptureDelivery) -> DeliveryResult<Manifest> {
        self.build_manifest_with_capabilities(pending, true, true)
    }

    fn build_manifest_with_capabilities(
        &self,
        pending: &PendingCaptureDelivery,
        include_client_name: bool,
        include_content_format: bool,
    ) -> DeliveryResult<Manifest> {
        let descriptors = pending
            .capture
            .attachment_capture
            .as_ref()
            .map(|a| a.attachments.as_slice())
            .unwrap_or(&[]);
        if descriptors.len() > 1 {
            return Err(DeliveryError::new("unsupported_media"));
        }
        let mut assets = Vec::new();
        for descriptor in descriptors {
            let mut asset = Asset {
                asset_id: descriptor.attachment_id.clone(),
                kind: match descriptor.role {
                    AttachmentRole::Audio => "audio",
                    AttachmentRole::Screenshot => "screenshot",
                    _ => return Err(DeliveryError::new("unsupported_media")),
                }
                .into(),
                mime_type: descriptor.media_type.clone(),
                filename: descriptor
                    .filename
                    .clone()
                    .unwrap_or_else(|| format!("capture-{}", descriptor.attachment_id)),
                byte_length: descriptor.expected_size,
                sha256: descriptor.sha256.clone(),
                width: descriptor.dimensions.as_ref().map(|d| d.width),
                height: descriptor.dimensions.as_ref().map(|d| d.height),
                duration_ms: None,
                sample_rate: None,
                channels: None,
            };
            if (asset.kind == "audio" && asset.byte_length > 125_829_120)
                || (asset.kind == "screenshot"
                    && (asset.byte_length > 5_242_880
                        || asset.width.is_some_and(|w| w > 8192)
                        || asset.height.is_some_and(|h| h > 8192)
                        || u64::from(asset.width.unwrap_or(0))
                            * u64::from(asset.height.unwrap_or(0))
                            > 32_000_000))
            {
                return Err(DeliveryError::new("permanent_oversize"));
            }
            let mut upload = self
                .spool
                .lock()
                .map_err(storage)?
                .attachment_upload(&pending.capture.receipt.capture_id, descriptor.clone())
                .map_err(unreadable)?;
            if asset.kind == "audio" {
                let mut header = Zeroizing::new([0_u8; 44]);
                upload.reader.read_exact(&mut *header).map_err(unreadable)?;
                let (rate, duration) = wav_metadata(&header, asset.byte_length)?;
                asset.duration_ms = Some(duration);
                asset.sample_rate = Some(rate);
                asset.channels = Some(1);
                if descriptor.duration_ms.is_some_and(|d| d != duration) {
                    return Err(DeliveryError::new("unsupported_media"));
                }
            }
            assets.push(asset);
        }
        let observation = observation(pending);
        let kind = if pending.parent_capture_id.is_some() {
            "annotation"
        } else if let Some(asset) = assets.first() {
            &asset.kind
        } else if observation.as_ref().is_some_and(|o| o.method != "paste") {
            "selection"
        } else {
            "text"
        }
        .to_owned();
        let mut text = pending.capture.text.clone();
        if text.is_empty()
            && assets
                .iter()
                .any(|a| a.kind == "audio" && a.filename.starts_with("interrupted-recording-"))
        {
            text = "Interrupted recording recovered after Capture stopped.".into();
        }
        let manifest = Manifest {
            protocol_version: 1,
            capture_id: pending.capture.receipt.capture_id.clone(),
            kind,
            created_at_ms: pending.capture.receipt.created_at_ms,
            text,
            title: pending.capture.title.clone(),
            destination: pending.capture.destination,
            client_name: if include_client_name {
                pending.capture.client_name.clone()
            } else {
                None
            },
            content_format: if include_content_format {
                pending.capture.content_format
            } else {
                None
            },
            observation,
            parent_capture_id: pending.parent_capture_id.clone(),
            parent_note_version: pending.parent_receipt.map(|(_, version)| version),
            assets,
        };
        validate_manifest(&manifest)?;
        Ok(manifest)
    }
    fn deliver_pending(
        &self,
        pending: &PendingCaptureDelivery,
        stopped: &AtomicBool,
    ) -> DeliveryResult<()> {
        if stopped.load(Ordering::Acquire) {
            return Err(DeliveryError::retry("transport_unavailable", 1));
        }
        let client = self.client.as_ref().map_err(|error| *error)?;
        let root = canonical_root(&pending.profile.rest_root)?;
        let password = self
            .passwords
            .load(&pending.profile.profile_id)?
            .ok_or(DeliveryError::new("credential_unavailable"))?;
        let frozen: Option<Manifest> = pending
            .manifest
            .as_ref()
            .map(|bytes| serde_json::from_slice(bytes).map_err(unreadable))
            .transpose()?;
        if let Some(manifest) = &frozen {
            validate_manifest(manifest)?;
        }
        let observed = observation(pending);
        let mut required = SourceFeatures::from_observation(if let Some(manifest) = &frozen {
            manifest.observation.as_ref()
        } else {
            observed.as_ref()
        });
        let (kind, title_required, task_required) = if let Some(manifest) = &frozen {
            (
                manifest.kind.clone(),
                manifest.title.is_some(),
                manifest.destination.is_some(),
            )
        } else {
            (
                pending_manifest_kind(pending)?.to_owned(),
                pending.capture.title.is_some(),
                pending.capture.destination.is_some(),
            )
        };
        required.title = title_required;
        required.task_kind = task_required.then_some(kind);
        required.client_name = frozen
            .as_ref()
            .is_some_and(|manifest| manifest.client_name.is_some());
        required.content_format = frozen
            .as_ref()
            .is_some_and(|manifest| manifest.content_format.is_some());
        let verified = verify_actor(
            client,
            &root,
            &pending.profile.username,
            &password,
            Some(pending.profile.actor_user_id),
            Some(stopped),
            required,
        )?;
        if stopped.load(Ordering::Acquire) {
            return Err(DeliveryError::retry("transport_unavailable", 1));
        }
        let bytes = if let Some(bytes) = &pending.manifest {
            Zeroizing::new(bytes.to_vec())
        } else {
            let manifest = self.build_manifest_with_capabilities(
                pending,
                verified.capture_client_names,
                verified.capture_markdown,
            )?;
            Zeroizing::new(serde_json::to_vec(&manifest).map_err(unreadable)?)
        };
        if bytes.len() > MAX_QUOTED_MANIFEST
            || (bytes.len() > MAX_JSON && !is_quoted_manifest(&bytes))
        {
            return Err(DeliveryError::new("permanent_oversize"));
        }
        let manifest: Manifest = serde_json::from_slice(&bytes).map_err(unreadable)?;
        validate_manifest(&manifest)?;
        if manifest.capture_id != pending.capture.receipt.capture_id
            || manifest.parent_capture_id != pending.parent_capture_id
            || pending.destination.profile_id.as_deref() != Some(&pending.profile.profile_id)
        {
            return Err(unreadable(()));
        }
        // The encrypted spool compares existing bytes and their profile-bound AAD.
        let digest = self
            .spool
            .lock()
            .map_err(storage)?
            .freeze_capture_request(&manifest.capture_id, &pending.profile.profile_id, &bytes)
            .map_err(storage)?;
        let session = CaptureSession {
            client,
            profile: &pending.profile,
            password: &password,
            manifest: &manifest,
            digest: &digest,
        };
        let known = root
            .join(&format!("captures/{}", manifest.capture_id))
            .map_err(invalid)?;
        let mut receipt = session.request(Method::GET, known.clone(), None, None)?;
        if receipt.as_ref().is_none_or(|r| r.state == "expired") {
            receipt = session.request(
                Method::POST,
                root.join("captures").map_err(invalid)?,
                Some(&bytes),
                Some(("X-Pandatask-Capture-SHA256", &digest)),
            )?;
        }
        let mut receipt = receipt.ok_or_else(|| invalid(()))?;
        if receipt.state == "purged" {
            return Err(DeliveryError::new("target_purged"));
        }
        if receipt.state == "uploading" {
            // Only authenticated local descriptors may open a reader. Server names are never paths.
            let descriptors = pending
                .capture
                .attachment_capture
                .as_ref()
                .map(|a| a.attachments.as_slice())
                .unwrap_or(&[]);
            for missing in &receipt.missing_chunks {
                let asset = manifest
                    .assets
                    .iter()
                    .find(|a| a.asset_id == missing.asset_id)
                    .ok_or_else(|| invalid(()))?;
                let descriptor = descriptors
                    .iter()
                    .find(|d| d.attachment_id == asset.asset_id)
                    .ok_or_else(|| unreadable(()))?;
                validate_descriptor_binding(asset, descriptor)?;
                let mut upload = self
                    .spool
                    .lock()
                    .map_err(storage)?
                    .attachment_upload(&manifest.capture_id, descriptor.clone())
                    .map_err(unreadable)?;
                let mut buffer = Zeroizing::new(vec![0_u8; CHUNK_BYTES as usize]);
                let mut next_missing = missing.indices.iter().peekable();
                for index in 0..asset.byte_length.div_ceil(CHUNK_BYTES) {
                    if stopped.load(Ordering::Acquire) {
                        return Err(DeliveryError::retry("transport_unavailable", 1));
                    }
                    let length =
                        (asset.byte_length - index * CHUNK_BYTES).min(CHUNK_BYTES) as usize;
                    upload
                        .reader
                        .read_exact(&mut buffer[..length])
                        .map_err(unreadable)?;
                    if next_missing
                        .peek()
                        .is_some_and(|missing| **missing == index)
                    {
                        next_missing.next();
                        let chunk_digest = format!("{:x}", Sha256::digest(&buffer[..length]));
                        let ack = session
                            .request(
                                Method::PUT,
                                root.join(&format!(
                                    "captures/{}/assets/{}/chunks/{index}",
                                    manifest.capture_id, asset.asset_id
                                ))
                                .map_err(invalid)?,
                                Some(&buffer[..length]),
                                Some(("X-Pandatask-Chunk-SHA256", &chunk_digest)),
                            )?
                            .ok_or_else(|| invalid(()))?;
                        if ack.state != "uploading"
                            || ack
                                .missing_chunks
                                .iter()
                                .any(|m| m.asset_id == asset.asset_id && m.indices.contains(&index))
                        {
                            return Err(invalid(()));
                        }
                    }
                    if next_missing.peek().is_none() {
                        break;
                    }
                }
            }
            if stopped.load(Ordering::Acquire) {
                return Err(DeliveryError::retry("transport_unavailable", 1));
            }
            receipt = session
                .request(
                    Method::POST,
                    root.join(&format!("captures/{}/commit", manifest.capture_id))
                        .map_err(invalid)?,
                    Some(b"{}"),
                    None,
                )?
                .ok_or_else(|| invalid(()))?;
        }
        if receipt.state == "purged" {
            return Err(DeliveryError::new("target_purged"));
        }
        if receipt.state != "committed" {
            return Err(DeliveryError::retry("upload_incomplete", 30));
        }
        let task_id = match receipt.task_id {
            ReceiptTaskId::Id(id) => Some(id),
            ReceiptTaskId::Absent | ReceiptTaskId::Null => None,
        };
        self.spool
            .lock()
            .map_err(storage)?
            .complete_capture_delivery_with_task(
                &manifest.capture_id,
                &pending.profile.profile_id,
                &digest,
                receipt.note_id,
                receipt.note_version,
                task_id,
            )
            .map_err(storage)
    }
}
fn validate_descriptor_binding(
    asset: &Asset,
    descriptor: &AttachmentDescriptor,
) -> DeliveryResult<()> {
    if asset.asset_id != descriptor.attachment_id
        || asset.byte_length != descriptor.expected_size
        || asset.sha256 != descriptor.sha256
        || asset.mime_type != descriptor.media_type
        || (asset.kind == "audio" && descriptor.role != AttachmentRole::Audio)
        || (asset.kind == "screenshot" && descriptor.role != AttachmentRole::Screenshot)
    {
        return Err(unreadable(()));
    }
    Ok(())
}
impl<K: KeyProvider, P: AppPasswordProvider> DeliveryDriver for Driver<K, P> {
    fn accepted_note_url(&self, capture_id: &str) -> DeliveryResult<Url> {
        let unavailable = || DeliveryError::new("note_link_unavailable");
        if !canonical_uuid(capture_id) {
            return Err(unavailable());
        }
        let (profile, note_id, task_id) = {
            let spool = self.spool.lock().map_err(storage)?;
            let destination = spool
                .destination_for_capture(capture_id)
                .map_err(|_| unavailable())?;
            let digest_valid = destination.request_digest.as_deref().is_some_and(|digest| {
                digest.len() == 64
                    && digest
                        .bytes()
                        .all(|byte| byte.is_ascii_digit() || (b'a'..=b'f').contains(&byte))
            });
            if destination.capture_id != capture_id
                || destination.state != "accepted"
                || !digest_valid
            {
                return Err(unavailable());
            }
            let note_id = destination.note_id.filter(|id| *id > 0);
            let task_id = destination.task_id.filter(|id| *id > 0);
            if note_id.is_none() && task_id.is_none() {
                return Err(unavailable());
            }
            let profile_id = destination
                .profile_id
                .as_deref()
                .filter(|id| canonical_uuid(id))
                .ok_or_else(unavailable)?;
            let profile = spool
                .connection_profiles()
                .map_err(storage)?
                .into_iter()
                .find(|profile| profile.profile_id == profile_id)
                .ok_or_else(unavailable)?;
            (profile, note_id, task_id)
        };
        let root = canonical_root(&profile.rest_root)?;
        let client = self.client.as_ref().map_err(|error| *error)?;
        let password = self
            .passwords
            .load(&profile.profile_id)?
            .ok_or(DeliveryError::new("credential_unavailable"))?;
        verify_actor(
            client,
            &root,
            &profile.username,
            &password,
            Some(profile.actor_user_id),
            None,
            SourceFeatures::default(),
        )?;
        let mut use_task = note_id.is_none();
        loop {
            let endpoint = if use_task {
                root.join(&format!("tasks/{}", task_id.ok_or_else(unavailable)?))
                    .map_err(|_| unavailable())?
            } else {
                let mut endpoint = root
                    .join(&format!("notes/{}", note_id.ok_or_else(unavailable)?))
                    .map_err(|_| unavailable())?;
                endpoint
                    .query_pairs_mut()
                    .append_pair("_fields", "note.frontend_url");
                endpoint
            };
            let (status, bytes, retry) = read_response(request(
                client,
                Method::GET,
                endpoint,
                (&profile.username, &password),
                None,
                None,
                "application/json",
            )?)?;
            if status == 404 {
                if !use_task && task_id.is_some() {
                    use_task = true;
                    continue;
                }
                return Err(unavailable());
            }
            if !(200..300).contains(&status) {
                return Err(http_error(status, &bytes, retry));
            }
            let response: serde_json::Value = serde_json::from_slice(&bytes).map_err(invalid)?;
            return verified_item_link(&root, &response, if use_task { "task" } else { "note" });
        }
    }
    fn connect(
        &self,
        root: &str,
        username: &str,
        password: Zeroizing<String>,
    ) -> DeliveryResult<ConnectionProfile> {
        let root = canonical_root(root)?;
        if username.is_empty()
            || username.contains(':')
            || username.chars().any(char::is_control)
            || password.is_empty()
            || password.chars().any(char::is_control)
        {
            return Err(DeliveryError::new("authentication_required"));
        }
        let client = self.client.as_ref().map_err(|error| *error)?;
        let verified = verify_actor(
            client,
            &root,
            username,
            &password,
            None,
            None,
            SourceFeatures::default(),
        )?;
        let actor = verified.actor;
        // Store the credential before the profile row so a vault failure
        // cannot leave a profile that has no password to deliver with.
        let existing = self
            .spool
            .lock()
            .map_err(storage)?
            .connection_profile_for(root.as_str(), actor)
            .map_err(storage)?;
        let is_new = existing.is_none();
        let profile_id = existing
            .map(|profile| profile.profile_id)
            .unwrap_or_else(|| uuid::Uuid::now_v7().to_string());
        self.passwords.store(&profile_id, &password)?;
        let profile = match self
            .spool
            .lock()
            .map_err(storage)?
            .save_connection_profile_with_id(&profile_id, root.as_str(), actor, username)
            .map_err(storage)
        {
            Ok(profile) => profile,
            Err(error) => {
                if is_new {
                    let _ = self.passwords.delete(&profile_id);
                }
                return Err(error);
            }
        };
        self.spool
            .lock()
            .map_err(storage)?
            .select_connection_profile(Some(&profile.profile_id))
            .map_err(storage)?;
        Ok(profile)
    }
    fn deliver(&self, stopped: &AtomicBool, attempts: &mut RetryAttempts) -> DeliveryResult<bool> {
        let Some(pending) = self
            .spool
            .lock()
            .map_err(storage)?
            .claim_capture_delivery()
            .map_err(storage)?
        else {
            return Ok(false);
        };
        let id = pending.capture.receipt.capture_id.clone();
        match self.deliver_pending(&pending, stopped) {
            Ok(()) => {
                attempts.remove(&id);
            }
            Err(mut error) => {
                if error.code == "upgrade_required" {
                    error = DeliveryError::retry("upgrade_required", 3600);
                }
                let previous = attempts.record_failure(&id);
                let delay = error.retry_seconds.map(|delay| {
                    if matches!(error.code, "server_unavailable" | "network_unavailable") {
                        delay.saturating_mul(1_u64 << previous.min(4)).min(300)
                    } else {
                        delay
                    }
                });
                let next = delay
                    .map(|seconds| {
                        now_ms().map(|now| now.saturating_add((seconds.min(3600) * 1000) as i64))
                    })
                    .transpose()?;
                self.spool
                    .lock()
                    .map_err(storage)?
                    .defer_capture_delivery(&id, error.code, next)
                    .map_err(storage)?;
            }
        }
        Ok(true)
    }
}

#[cfg(test)]
#[path = "pandatask_delivery_tests.rs"]
mod tests;
