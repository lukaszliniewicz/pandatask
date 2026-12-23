use super::*;
use crate::{
    capture::{
        AttachmentDimensions, CaptureContentFormat, CaptureDestinationKind, CaptureEnvelopeKind,
        CaptureReceipt, DecryptedCapture, DeliveryState, SourceCaptureAction,
        SourceObservationCapture,
    },
    key_store::TestKeyProvider,
    spool::{AttachmentInput, CaptureDestination},
};
use std::{
    io::{Cursor, Write},
    net::{TcpListener, TcpStream},
    time::Instant,
};

#[derive(Clone, Default)]
struct Passwords(Arc<Mutex<HashMap<String, String>>>);
impl AppPasswordProvider for Passwords {
    fn load(&self, id: &str) -> DeliveryResult<Option<Zeroizing<String>>> {
        Ok(self.0.lock().unwrap().get(id).cloned().map(Zeroizing::new))
    }
    fn store(&self, id: &str, password: &str) -> DeliveryResult<()> {
        self.0.lock().unwrap().insert(id.into(), password.into());
        Ok(())
    }
    fn delete(&self, id: &str) -> DeliveryResult<()> {
        self.0.lock().unwrap().remove(id);
        Ok(())
    }
}
struct Request {
    method: String,
    path: String,
    headers: String,
    body: Vec<u8>,
}
struct Reply {
    status: u16,
    body: Vec<u8>,
    extra: String,
    drop_response: bool,
}
fn reply(status: u16, body: serde_json::Value) -> Reply {
    Reply {
        status,
        body: serde_json::to_vec(&body).unwrap(),
        extra: String::new(),
        drop_response: false,
    }
}
struct Server {
    root: String,
    requests: Arc<Mutex<Vec<Request>>>,
    join: Option<JoinHandle<()>>,
}
impl Server {
    fn start(count: usize, mut handler: impl FnMut(&Request) -> Reply + Send + 'static) -> Self {
        let listener = TcpListener::bind("127.0.0.1:0").unwrap();
        listener.set_nonblocking(true).unwrap();
        let root = format!(
            "http://{}/sub/wp-json/pandatask/v1/",
            listener.local_addr().unwrap()
        );
        let requests = Arc::new(Mutex::new(Vec::new()));
        let recorded = Arc::clone(&requests);
        let join = thread::spawn(move || {
            let deadline = Instant::now() + Duration::from_secs(12);
            for _ in 0..count {
                let mut stream = loop {
                    match listener.accept() {
                        Ok((s, _)) => break s,
                        Err(e) if e.kind() == std::io::ErrorKind::WouldBlock => {
                            assert!(
                                Instant::now() < deadline,
                                "synthetic server request deadline"
                            );
                            thread::sleep(Duration::from_millis(2));
                        }
                        Err(_) => panic!("synthetic accept failed"),
                    }
                };
                stream
                    .set_read_timeout(Some(Duration::from_secs(2)))
                    .unwrap();
                stream
                    .set_write_timeout(Some(Duration::from_secs(2)))
                    .unwrap();
                let request = read_request(&mut stream);
                let result = handler(&request);
                recorded.lock().unwrap().push(request);
                if !result.drop_response {
                    write!(stream,"HTTP/1.1 {} Synthetic\r\nContent-Length: {}\r\nContent-Type: application/json\r\nConnection: close\r\n{}\r\n",result.status,result.body.len(),result.extra).unwrap();
                    stream.write_all(&result.body).unwrap();
                }
            }
        });
        Self {
            root,
            requests,
            join: Some(join),
        }
    }
    fn finish(mut self) -> Vec<Request> {
        self.join.take().unwrap().join().unwrap();
        Arc::try_unwrap(self.requests)
            .ok()
            .unwrap()
            .into_inner()
            .unwrap()
    }
}
fn read_request(stream: &mut TcpStream) -> Request {
    let mut bytes = Vec::new();
    let end = loop {
        let mut byte = [0];
        stream.read_exact(&mut byte).unwrap();
        bytes.push(byte[0]);
        assert!(bytes.len() < 16384);
        if bytes.ends_with(b"\r\n\r\n") {
            break bytes.len();
        }
    };
    let headers = String::from_utf8(bytes).unwrap();
    let mut first = headers.lines().next().unwrap().split_whitespace();
    let method = first.next().unwrap().into();
    let path = first.next().unwrap().into();
    let length = headers
        .lines()
        .filter_map(|l| l.split_once(':'))
        .find(|(key, _)| key.eq_ignore_ascii_case("content-length"))
        .map(|(_, v)| v.trim().parse::<usize>().unwrap())
        .unwrap_or(0);
    assert!(length <= CHUNK_BYTES as usize);
    let mut body = vec![0; length];
    stream.read_exact(&mut body).unwrap();
    let _ = end;
    Request {
        method,
        path,
        headers,
        body,
    }
}
fn caps(actor: u64) -> serde_json::Value {
    serde_json::json!({"protocol_version":1,"observation_version":1,"actor_user_id":actor,"chunk_bytes":1048576,"max_manifest_bytes":131072,"max_text_bytes":65536,"max_assets":20,"max_media_bytes":536870912,"max_image_bytes":5242880,"max_image_edge":8192,"max_image_pixels":32000000,"max_audio_bytes":125829120,"max_audio_duration_ms":300000,"min_audio_sample_rate":8000,"max_audio_sample_rate":192000,"audio_channels":1,"max_note_content_characters":200000,"kinds":["text","selection","audio","screenshot","annotation"]})
}
fn auth(request: &Request) -> Option<Reply> {
    if request.path.ends_with("/wp/v2/users/me") {
        Some(reply(200, serde_json::json!({"id":7})))
    } else if request.path.ends_with("/capture-capabilities") {
        Some(reply(200, caps(7)))
    } else {
        None
    }
}
fn receipt(id: &str, digest: &str, state: &str, missing: serde_json::Value) -> Reply {
    reply(
        200,
        serde_json::json!({"protocol_version":1,"capture_id":id,"request_digest":digest,"state":state,"note_id":if state=="committed"{Some(55)}else{None},"note_version":if state=="committed"{Some(3)}else{None},"missing_chunks":missing,"replayed":false}),
    )
}
type TestDriver = Driver<TestKeyProvider, Passwords>;
fn setup(root: &str) -> (tempfile::TempDir, TestDriver, ConnectionProfile) {
    let dir = tempfile::tempdir().unwrap();
    let mut spool = Spool::open(
        dir.path().join("vault/spool.sqlite3"),
        TestKeyProvider::new([73; 32]),
    )
    .unwrap();
    let profile = spool
        .save_connection_profile(root, 7, "synthetic-user")
        .unwrap();
    spool
        .select_connection_profile(Some(&profile.profile_id))
        .unwrap();
    let passwords = Passwords::default();
    passwords
        .store(&profile.profile_id, "synthetic-password")
        .unwrap();
    (
        dir,
        Driver {
            spool: Arc::new(Mutex::new(spool)),
            passwords,
            client: client(),
        },
        profile,
    )
}
fn text_pending(fixture: &str) -> PendingCaptureDelivery {
    let manifest: Manifest = serde_json::from_str(fixture).unwrap();
    let id = manifest.capture_id;
    let attachment_capture =
        manifest
            .assets
            .first()
            .map(|_| crate::capture::DecodedAttachmentCapture {
                kind: if manifest.kind == "audio" {
                    CaptureEnvelopeKind::Voice
                } else {
                    CaptureEnvelopeKind::Screenshot
                },
                attachments: manifest
                    .assets
                    .iter()
                    .map(|asset| AttachmentDescriptor {
                        attachment_id: asset.asset_id.clone(),
                        role: if asset.kind == "audio" {
                            AttachmentRole::Audio
                        } else {
                            AttachmentRole::Screenshot
                        },
                        media_type: asset.mime_type.clone(),
                        expected_size: asset.byte_length,
                        sha256: asset.sha256.clone(),
                        filename: Some(asset.filename.clone()),
                        dimensions: asset
                            .width
                            .zip(asset.height)
                            .map(|(width, height)| AttachmentDimensions { width, height }),
                        duration_ms: asset.duration_ms,
                    })
                    .collect(),
            });
    PendingCaptureDelivery {
        destination: CaptureDestination {
            capture_id: id.clone(),
            profile_id: Some("0199a000-0000-7000-8000-000000000090".into()),
            state: "uploading".into(),
            error_code: None,
            note_id: None,
            note_version: None,
            task_id: None,
            request_digest: None,
            next_retry_at_ms: None,
        },
        profile: ConnectionProfile {
            profile_id: "0199a000-0000-7000-8000-000000000090".into(),
            rest_root: "https://example.invalid/wp-json/pandatask/v1/".into(),
            actor_user_id: 7,
            username: "synthetic-user".into(),
        },
        capture: DecryptedCapture {
            receipt: CaptureReceipt {
                capture_id: id,
                created_at_ms: manifest.created_at_ms,
                delivery_state: DeliveryState::Pending,
                idempotency_key: "synthetic".into(),
            },
            text: manifest.text.clone(),
            title: manifest.title.clone(),
            destination: manifest.destination,
            client_name: manifest.client_name.clone(),
            content_format: manifest.content_format,
            browser_selection: None,
            source_observation: None,
            attachment_capture,
        },
        manifest: None,
        parent_capture_id: None,
        parent_receipt: None,
    }
}
#[test]
fn fixtures_preserve_exact_wire_order_text_and_hash() {
    let (_dir, driver, _) = setup("https://example.invalid/wp-json/pandatask/v1/");
    let fixture = include_str!("../../contracts/text-v1.json").trim_end();
    let mut pending = text_pending(fixture);
    let manifest = driver.build_manifest(&pending).unwrap();
    let bytes = serde_json::to_vec(&manifest).unwrap();
    assert_eq!(bytes, fixture.as_bytes());
    assert_eq!(
        format!("{:x}", Sha256::digest(&bytes)),
        "8db4f73203eef33382d32f79bc1849cb4f6221c0e134c65da3f3d9001c05759e"
    );
    let fixture = include_str!("../../contracts/selection-v1.json").trim_end();
    pending = text_pending(fixture);
    let mut source = SourceObservationCapture::desktop_accessibility_selection(
        SourceCaptureAction::Save,
        pending.capture.receipt.created_at_ms,
        Some("Synthetic Reader".into()),
        Some("Fixture document — Reader".into()),
    );
    source.source.title = Some("Fixture document".into());
    // This retained protocol fixture describes its original producer version.
    source.source.producer.version = "0.1.0".into();
    pending.capture.source_observation = Some(source);
    assert_eq!(
        serde_json::to_vec(&driver.build_manifest(&pending).unwrap()).unwrap(),
        fixture.as_bytes()
    );
}
#[test]
fn local_only_has_no_transport_and_errors_are_redacted() {
    let controller = CaptureDeliveryController::local_only();
    let error = controller
        .connect(
            "https://secret.invalid/wp-json/pandatask/v1/",
            "private-user",
            Zeroizing::new("private-password".into()),
        )
        .unwrap_err();
    assert_eq!(format!("{error:?}"), "transport_unavailable");
    controller.wake();
    controller.stop();
}
#[test]
fn roots_reject_credential_and_insecure_destinations() {
    for root in [
        "http://example.invalid/wp-json/pandatask/v1/",
        "http://localhost:1234/wp-json/pandatask/v1/",
        "https://u:p@example.invalid/wp-json/pandatask/v1/",
        "https://@example.invalid/wp-json/pandatask/v1/",
        "https://example.invalid/wp-json/pandatask/v1/?x=1",
        "https://example.invalid/wp-json/pandatask/v1/#x",
        "https://example.invalid/wp-json/pandatask/v1/\n",
    ] {
        assert!(canonical_root(root).is_err());
    }
    assert_eq!(
        canonical_root("https://EXAMPLE.invalid/sub/wp-json/pandatask/v1")
            .unwrap()
            .as_str(),
        "https://example.invalid/sub/wp-json/pandatask/v1/"
    );
}
#[test]
fn connect_verifies_actor_and_rotates_stable_profile_without_returning_secret() {
    let server = Server::start(4, |r| auth(r).unwrap());
    let (_dir, driver, old) = setup(&server.root);
    let profile = driver
        .connect(
            &server.root,
            "synthetic-user",
            Zeroizing::new("rotated-synthetic-password".into()),
        )
        .unwrap();
    assert_eq!(profile.profile_id, old.profile_id);
    assert!(
        !serde_json::to_string(&profile)
            .unwrap()
            .contains("password")
    );
    assert_eq!(
        &**driver.passwords.load(&profile.profile_id).unwrap().unwrap(),
        "rotated-synthetic-password"
    );
    let second = driver
        .connect(
            &server.root,
            "synthetic-user",
            Zeroizing::new("another-synthetic-password".into()),
        )
        .unwrap();
    assert_eq!(second.profile_id, profile.profile_id);
    assert_eq!(server.finish().len(), 4);
}
#[test]
fn wrong_actor_cannot_reserve_or_replace_password() {
    let server = Server::start(1, |_| reply(200, serde_json::json!({"id":8})));
    let (_dir, driver, _) = setup(&server.root);
    let capture = driver
        .spool
        .lock()
        .unwrap()
        .save_text_capture("synthetic thought")
        .unwrap();
    assert!(
        driver
            .deliver(&AtomicBool::new(false), &mut RetryAttempts::new())
            .unwrap()
    );
    let destinations = driver
        .spool
        .lock()
        .unwrap()
        .capture_destinations(10)
        .unwrap();
    assert_eq!(destinations[0].capture_id, capture.capture_id);
    assert_eq!(
        destinations[0].error_code.as_deref(),
        Some("actor_mismatch")
    );
    assert_eq!(destinations[0].state, "needs_attention");
    assert_eq!(server.finish().len(), 1);
}
#[test]
fn redirects_never_forward_credentials() {
    let target = TcpListener::bind("127.0.0.1:0").unwrap();
    target.set_nonblocking(true).unwrap();
    let address = target.local_addr().unwrap();
    let server = Server::start(1, move |_| Reply {
        status: 302,
        body: Vec::new(),
        extra: format!("Location: http://{address}/stolen\r\n"),
        drop_response: false,
    });
    let (_dir, driver, _) = setup(&server.root);
    let error = driver
        .connect(
            &server.root,
            "synthetic-user",
            Zeroizing::new("synthetic-password".into()),
        )
        .unwrap_err();
    assert_eq!(error.code(), "redirect_refused");
    assert!(target.accept().is_err());
    assert_eq!(server.finish().len(), 1);
}
#[test]
fn malformed_and_oversized_responses_never_persist_credentials() {
    for oversized in [false, true] {
        let server = Server::start(1, move |_| Reply {
            status: 200,
            body: if oversized {
                vec![b' '; MAX_JSON + 1]
            } else {
                b"not JSON".to_vec()
            },
            extra: String::new(),
            drop_response: false,
        });
        let (_dir, driver, _) = setup(&server.root);
        assert_eq!(
            driver
                .connect(
                    &server.root,
                    "synthetic-user",
                    Zeroizing::new("different-synthetic-password".into())
                )
                .unwrap_err()
                .code(),
            "invalid_response"
        );
        assert_eq!(
            driver.passwords.0.lock().unwrap().values().next().unwrap(),
            "synthetic-password"
        );
        server.finish();
    }
}
fn save_image(driver: &TestDriver, bytes: Vec<u8>, dimensions: AttachmentDimensions) -> String {
    let descriptor = AttachmentDescriptor {
        attachment_id: "0199a000-0000-7000-8000-000000000077".into(),
        role: AttachmentRole::Screenshot,
        media_type: "image/png".into(),
        expected_size: bytes.len() as u64,
        sha256: format!("{:x}", Sha256::digest(&bytes)),
        filename: Some("synthetic.png".into()),
        dimensions: Some(dimensions),
        duration_ms: None,
    };
    driver
        .spool
        .lock()
        .unwrap()
        .save_attachment_capture(
            CaptureEnvelopeKind::Screenshot,
            None,
            AttachmentInput {
                descriptor,
                reader: Cursor::new(bytes),
            },
        )
        .unwrap()
        .capture_id
}
#[test]
fn missing_chunks_upload_only_bounded_original_ranges_with_raw_digest() {
    let mut identity = String::new();
    let mut digest = String::new();
    let asset = "0199a000-0000-7000-8000-000000000077";
    let server = Server::start(6, move |r| {
        if let Some(auth) = auth(r) {
            return auth;
        }
        if r.method == "GET" {
            return reply(404, serde_json::json!({"code":"not_found"}));
        }
        if r.path.ends_with("/captures") {
            let m: Manifest = serde_json::from_slice(&r.body).unwrap();
            identity = m.capture_id;
            digest = format!("{:x}", Sha256::digest(&r.body));
            assert!(r.headers.contains(&digest));
            return receipt(
                &identity,
                &digest,
                "uploading",
                serde_json::json!([{"asset_id":asset,"indices":[1]}]),
            );
        }
        if r.method == "PUT" {
            assert!(r.path.ends_with("/chunks/1"));
            assert_eq!(r.body, vec![43; 17]);
            assert!(r.headers.to_ascii_lowercase().contains(&format!(
                "x-pandatask-chunk-sha256: {:x}",
                Sha256::digest(&r.body)
            )));
            return receipt(&identity, &digest, "uploading", serde_json::json!([]));
        }
        assert!(r.path.ends_with("/commit"));
        assert_eq!(r.body, b"{}");
        receipt(&identity, &digest, "committed", serde_json::json!([]))
    });
    let (_dir, driver, _) = setup(&server.root);
    let mut bytes = vec![9; CHUNK_BYTES as usize];
    bytes.extend([43; 17]);
    let id = save_image(
        &driver,
        bytes,
        AttachmentDimensions {
            width: 1024,
            height: 1024,
        },
    );
    assert!(
        driver
            .deliver(&AtomicBool::new(false), &mut RetryAttempts::new())
            .unwrap()
    );
    let spool = driver.spool.lock().unwrap();
    let destination = spool.capture_destinations(10).unwrap().remove(0);
    assert_eq!(destination.state, "accepted");
    assert_eq!(destination.note_id, Some(55));
    let original = spool.get_capture(&id).unwrap();
    let descriptor = original.attachment_capture.unwrap().attachments.remove(0);
    let mut retained = spool.attachment_upload(&id, descriptor).unwrap();
    assert_eq!(
        std::io::copy(&mut retained.reader, &mut std::io::sink()).unwrap(),
        CHUNK_BYTES + 17
    );
    drop(spool);
    let requests = server.finish();
    assert_eq!(requests.iter().filter(|r| r.method == "PUT").count(), 1);
}
#[test]
fn lost_post_response_reconciles_after_restart_without_a_second_note() {
    let mut id = String::new();
    let mut digest = String::new();
    let mut note_count = 0;
    let server = Server::start(7, move |r| {
        if let Some(auth) = auth(r) {
            return auth;
        }
        if r.method == "GET" {
            return if note_count == 0 {
                reply(404, serde_json::json!({"code":"not_found"}))
            } else {
                receipt(&id, &digest, "committed", serde_json::json!([]))
            };
        }
        assert!(r.path.ends_with("/captures"));
        let m: Manifest = serde_json::from_slice(&r.body).unwrap();
        id = m.capture_id;
        digest = format!("{:x}", Sha256::digest(&r.body));
        note_count += 1;
        assert_eq!(note_count, 1);
        let mut response = receipt(&id, &digest, "committed", serde_json::json!([]));
        response.drop_response = true;
        response
    });
    let (dir, driver, profile) = setup(&server.root);
    let id = driver
        .spool
        .lock()
        .unwrap()
        .save_text_capture("Synthetic immutable thought.")
        .unwrap()
        .capture_id;
    let mut attempts = RetryAttempts::new();
    driver
        .deliver(&AtomicBool::new(false), &mut attempts)
        .unwrap();
    assert_eq!(
        driver
            .spool
            .lock()
            .unwrap()
            .capture_destinations(10)
            .unwrap()[0]
            .error_code
            .as_deref(),
        Some("network_unavailable")
    );
    let passwords = driver.passwords.clone();
    drop(driver);
    let spool = Spool::open(
        dir.path().join("vault/spool.sqlite3"),
        TestKeyProvider::new([73; 32]),
    )
    .unwrap();
    let driver = Driver {
        spool: Arc::new(Mutex::new(spool)),
        passwords,
        client: client(),
    };
    driver
        .spool
        .lock()
        .unwrap()
        .retry_capture_delivery()
        .unwrap();
    driver
        .deliver(&AtomicBool::new(false), &mut RetryAttempts::new())
        .unwrap();
    let destination = driver
        .spool
        .lock()
        .unwrap()
        .capture_destinations(10)
        .unwrap()
        .remove(0);
    assert_eq!(destination.capture_id, id);
    assert_eq!(destination.profile_id, Some(profile.profile_id));
    assert_eq!(destination.state, "accepted");
    assert_eq!(
        server
            .finish()
            .iter()
            .filter(|r| r.method == "POST")
            .count(),
        1
    );
}
#[test]
fn lost_commit_response_reconciles_without_reupload_or_duplicate_commit() {
    let mut id = String::new();
    let mut digest = String::new();
    let mut committed = false;
    let asset = "0199a000-0000-7000-8000-000000000077";
    let server = Server::start(9, move |r| {
        if let Some(auth) = auth(r) {
            return auth;
        }
        if r.method == "GET" {
            return if committed {
                receipt(&id, &digest, "committed", serde_json::json!([]))
            } else {
                reply(404, serde_json::json!({"code":"not_found"}))
            };
        }
        if r.path.ends_with("/captures") {
            let m: Manifest = serde_json::from_slice(&r.body).unwrap();
            id = m.capture_id;
            digest = format!("{:x}", Sha256::digest(&r.body));
            return receipt(
                &id,
                &digest,
                "uploading",
                serde_json::json!([{"asset_id":asset,"indices":[0]}]),
            );
        }
        if r.method == "PUT" {
            return receipt(&id, &digest, "uploading", serde_json::json!([]));
        }
        assert!(!committed);
        committed = true;
        let mut response = receipt(&id, &digest, "committed", serde_json::json!([]));
        response.drop_response = true;
        response
    });
    let (_dir, driver, _) = setup(&server.root);
    save_image(
        &driver,
        vec![2; 1024],
        AttachmentDimensions {
            width: 1,
            height: 1,
        },
    );
    let mut attempts = RetryAttempts::new();
    driver
        .deliver(&AtomicBool::new(false), &mut attempts)
        .unwrap();
    driver
        .spool
        .lock()
        .unwrap()
        .retry_capture_delivery()
        .unwrap();
    driver
        .deliver(&AtomicBool::new(false), &mut attempts)
        .unwrap();
    assert_eq!(
        driver
            .spool
            .lock()
            .unwrap()
            .capture_destinations(10)
            .unwrap()[0]
            .state,
        "accepted"
    );
    let requests = server.finish();
    assert_eq!(
        requests
            .iter()
            .filter(|r| r.path.ends_with("/commit"))
            .count(),
        1
    );
    assert_eq!(requests.iter().filter(|r| r.method == "PUT").count(), 1);
}
#[test]
fn expired_generation_restarts_with_exact_frozen_bytes() {
    let server = Server::start(4, |r| {
        if let Some(auth) = auth(r) {
            return auth;
        }
        if r.method == "GET" {
            let id = r.path.rsplit('/').next().unwrap();
            let manifest = Manifest {
                protocol_version: 1,
                capture_id: id.into(),
                kind: "text".into(),
                created_at_ms: 1,
                text: "frozen synthetic text".into(),
                title: None,
                destination: None,
                client_name: None,
                content_format: None,
                observation: None,
                parent_capture_id: None,
                parent_note_version: None,
                assets: Vec::new(),
            };
            let mut bytes = serde_json::to_vec(&manifest).unwrap();
            bytes.push(b'\n');
            return receipt(
                id,
                &format!("{:x}", Sha256::digest(bytes)),
                "expired",
                serde_json::json!([]),
            );
        }
        assert!(r.body.ends_with(b"\n"));
        let m: Manifest = serde_json::from_slice(&r.body).unwrap();
        assert_eq!(m.text, "frozen synthetic text");
        receipt(
            &m.capture_id,
            &format!("{:x}", Sha256::digest(&r.body)),
            "committed",
            serde_json::json!([]),
        )
    });
    let (_dir, driver, profile) = setup(&server.root);
    let id = driver
        .spool
        .lock()
        .unwrap()
        .save_text_capture("local text must never replace frozen bytes")
        .unwrap()
        .capture_id;
    let m = Manifest {
        protocol_version: 1,
        capture_id: id.clone(),
        kind: "text".into(),
        created_at_ms: 1,
        text: "frozen synthetic text".into(),
        title: None,
        destination: None,
        client_name: None,
        content_format: None,
        observation: None,
        parent_capture_id: None,
        parent_note_version: None,
        assets: Vec::new(),
    };
    let mut bytes = serde_json::to_vec(&m).unwrap();
    bytes.push(b'\n');
    driver
        .spool
        .lock()
        .unwrap()
        .freeze_capture_request(&id, &profile.profile_id, &bytes)
        .unwrap();
    driver
        .deliver(&AtomicBool::new(false), &mut RetryAttempts::new())
        .unwrap();
    assert_eq!(
        driver
            .spool
            .lock()
            .unwrap()
            .capture_destinations(10)
            .unwrap()[0]
            .state,
        "accepted"
    );
    let requests = server.finish();
    assert_eq!(requests.last().unwrap().body, bytes);
}
#[test]
fn oversized_original_requires_attention_and_is_never_uploaded() {
    let server = Server::start(2, |r| auth(r).unwrap());
    let (_dir, driver, _) = setup(&server.root);
    let id = save_image(
        &driver,
        vec![1; 5_242_881],
        AttachmentDimensions {
            width: 1,
            height: 1,
        },
    );
    driver
        .deliver(&AtomicBool::new(false), &mut RetryAttempts::new())
        .unwrap();
    let spool = driver.spool.lock().unwrap();
    let destination = spool.capture_destinations(10).unwrap().remove(0);
    assert_eq!(destination.state, "needs_attention");
    assert_eq!(
        destination.error_code.as_deref(),
        Some("permanent_oversize")
    );
    assert!(spool.get_capture(&id).is_ok());
    assert!(destination.request_digest.is_none());
    assert_eq!(server.finish().len(), 2);
}
#[test]
fn receipt_validation_rejects_unknown_assets_indices_and_ambiguous_acceptance() {
    let mut m: Manifest =
        serde_json::from_str(include_str!("../../contracts/text-v1.json")).unwrap();
    let digest = "a".repeat(64);
    for response in [
        serde_json::json!({"protocol_version":1,"capture_id":m.capture_id,"request_digest":digest,"state":"committed","note_id":0,"note_version":1,"missing_chunks":[],"replayed":false}),
        serde_json::json!({"protocol_version":1,"capture_id":m.capture_id,"request_digest":digest,"state":"uploading","note_id":null,"note_version":null,"missing_chunks":[{"asset_id":"0199a000-0000-7000-8000-000000000077","indices":[0]}],"replayed":false}),
    ] {
        let r: Receipt = serde_json::from_value(response).unwrap();
        assert!(r.validate(&m, &digest).is_err());
    }
    m.assets.push(Asset {
        asset_id: "0199a000-0000-7000-8000-000000000077".into(),
        kind: "screenshot".into(),
        mime_type: "image/png".into(),
        filename: "synthetic.png".into(),
        byte_length: 2,
        sha256: "b".repeat(64),
        width: Some(1),
        height: Some(1),
        duration_ms: None,
        sample_rate: None,
        channels: None,
    });
    for indices in [vec![1], vec![0, 0], vec![u64::MAX]] {
        let r:Receipt=serde_json::from_value(serde_json::json!({"protocol_version":1,"capture_id":m.capture_id,"request_digest":digest,"state":"uploading","note_id":null,"note_version":null,"missing_chunks":[{"asset_id":m.assets[0].asset_id,"indices":indices}],"replayed":false})).unwrap();
        assert!(r.validate(&m, &digest).is_err());
    }
}
#[test]
fn source_mapping_preserves_observed_app_document_uri_and_original_producer_version() {
    let (_dir, driver, _) = setup("https://example.invalid/wp-json/pandatask/v1/");
    let mut pending = text_pending(include_str!("../../contracts/text-v1.json"));
    let mut source = SourceObservationCapture::desktop_accessibility_selection(
        SourceCaptureAction::Save,
        pending.capture.receipt.created_at_ms,
        Some("Firefox".into()),
        Some("Article — Firefox".into()),
    )
    .with_document_context(
        Some("Article".into()),
        Some("https://example.test/article".into()),
    );
    source.source.producer.version = "9.8.7".into();
    pending.capture.source_observation = Some(source);
    let o = driver
        .build_manifest(&pending)
        .unwrap()
        .observation
        .unwrap();
    assert_eq!(o.application.as_deref(), Some("Firefox"));
    assert_eq!(o.window.as_deref(), Some("Article — Firefox"));
    assert_eq!(o.document_title.as_deref(), Some("Article"));
    assert_eq!(
        o.document_uri.as_deref(),
        Some("https://example.test/article")
    );
    assert_eq!(o.producer_version, "9.8.7");
}

#[test]
fn source_mapping_never_infers_paste_context_and_keeps_legacy_import_explicit() {
    let (_dir, driver, _) = setup("https://example.invalid/wp-json/pandatask/v1/");
    let mut pending = text_pending(include_str!("../../contracts/text-v1.json"));
    let mut source = SourceObservationCapture::desktop_clipboard(
        SourceCaptureAction::Save,
        pending.capture.receipt.created_at_ms,
    );
    source.source.application = Some("untrusted clipboard hint".into());
    source.source.url = Some("https://example.invalid/hint".into());
    pending.capture.source_observation = Some(source);
    let manifest = driver.build_manifest(&pending).unwrap();
    assert_eq!(manifest.kind, "text");
    let o = manifest.observation.unwrap();
    assert_eq!(o.method, "paste");
    assert!(o.application.is_none());
    assert!(o.document_uri.is_none());
    pending
        .capture
        .source_observation
        .as_mut()
        .unwrap()
        .source
        .producer
        .identity = "carlina-compass".into();
    let manifest = driver.build_manifest(&pending).unwrap();
    assert_eq!(manifest.observation.unwrap().method, "legacy_import");
}
#[test]
fn annotation_parent_identity_and_version_are_frozen_together() {
    let (_dir, driver, _) = setup("https://example.invalid/wp-json/pandatask/v1/");
    let mut pending = text_pending(include_str!("../../contracts/text-v1.json"));
    pending.parent_capture_id = Some("0199a000-0000-7000-8000-000000000088".into());
    pending.parent_receipt = Some((55, 4));
    let manifest = driver.build_manifest(&pending).unwrap();
    assert_eq!(manifest.kind, "annotation");
    assert_eq!(manifest.parent_capture_id, pending.parent_capture_id);
    assert_eq!(manifest.parent_note_version, Some(4));
    pending.parent_receipt = None;
    assert!(driver.build_manifest(&pending).is_err());
}
#[test]
fn canonical_pcm_wav_metadata_and_interrupted_marker_preserve_original_text() {
    let (_dir, driver, _) = setup("https://example.invalid/wp-json/pandatask/v1/");
    let mut bytes = vec![0; 44 + 16000];
    bytes[..4].copy_from_slice(b"RIFF");
    let riff = (bytes.len() - 8) as u32;
    bytes[4..8].copy_from_slice(&riff.to_le_bytes());
    bytes[8..16].copy_from_slice(b"WAVEfmt ");
    bytes[16..20].copy_from_slice(&16_u32.to_le_bytes());
    bytes[20..24].copy_from_slice(&[1, 0, 1, 0]);
    bytes[24..28].copy_from_slice(&8000_u32.to_le_bytes());
    bytes[28..32].copy_from_slice(&16000_u32.to_le_bytes());
    bytes[32..36].copy_from_slice(&[2, 0, 16, 0]);
    bytes[36..40].copy_from_slice(b"data");
    bytes[40..44].copy_from_slice(&16000_u32.to_le_bytes());
    let descriptor = AttachmentDescriptor {
        attachment_id: "0199a000-0000-7000-8000-000000000077".into(),
        role: AttachmentRole::Audio,
        media_type: "audio/wav".into(),
        expected_size: bytes.len() as u64,
        sha256: format!("{:x}", Sha256::digest(&bytes)),
        filename: Some("interrupted-recording-synthetic.wav".into()),
        dimensions: None,
        duration_ms: Some(1000),
    };
    driver
        .spool
        .lock()
        .unwrap()
        .save_attachment_capture(
            CaptureEnvelopeKind::Voice,
            None,
            AttachmentInput {
                descriptor,
                reader: Cursor::new(bytes),
            },
        )
        .unwrap();
    let mut pending = driver
        .spool
        .lock()
        .unwrap()
        .claim_capture_delivery()
        .unwrap()
        .unwrap();
    let manifest = driver.build_manifest(&pending).unwrap();
    assert_eq!(
        manifest.text,
        "Interrupted recording recovered after Capture stopped."
    );
    assert_eq!(manifest.assets[0].sample_rate, Some(8000));
    assert_eq!(manifest.assets[0].channels, Some(1));
    assert_eq!(manifest.assets[0].duration_ms, Some(1000));
    pending.capture.text = "My original synthetic description".into();
    assert_eq!(
        driver.build_manifest(&pending).unwrap().text,
        pending.capture.text
    );
}
#[test]
fn retry_after_and_status_codes_are_bounded_and_redacted() {
    for (status, code) in [
        (401, "authentication_required"),
        (403, "authentication_required"),
        (409, "manifest_conflict"),
        (410, "target_purged"),
        (413, "permanent_oversize"),
        (426, "upgrade_required"),
        (429, "rate_limited"),
        (503, "server_unavailable"),
    ] {
        assert_eq!(
            http_error(status, b"private synthetic text", None).code(),
            code
        );
    }
    assert_eq!(
        http_error(
            409,
            b"{\"code\":\"pandatask_capture_note_version_conflict\"}",
            None
        )
        .code(),
        "note_conflict"
    );
    let server = Server::start(1, |_| Reply {
        status: 429,
        body: b"{}".to_vec(),
        extra: "Retry-After: 999999\r\n".into(),
        drop_response: false,
    });
    let (_dir, driver, _) = setup(&server.root);
    let error = driver
        .connect(
            &server.root,
            "synthetic-user",
            Zeroizing::new("synthetic-password".into()),
        )
        .unwrap_err();
    assert_eq!(error.retry_seconds, Some(3600));
    server.finish();
}
#[test]
fn active_profile_change_never_retargets_older_captures() {
    let mut actor = 7;
    let server = Server::start(5, move |r| {
        if r.path.ends_with("/wp/v2/users/me") {
            return reply(200, serde_json::json!({"id":actor}));
        }
        if r.path.ends_with("/capture-capabilities") {
            let response = reply(200, caps(actor));
            actor = 8;
            return response;
        }
        panic!("no capture mutation is authorized under the changed actor");
    });
    let (_dir, driver, old) = setup(&server.root);
    let old_capture = driver
        .spool
        .lock()
        .unwrap()
        .save_text_capture("Synthetic old-account capture")
        .unwrap()
        .capture_id;
    driver
        .connect(
            &server.root,
            "synthetic-user",
            Zeroizing::new("first-synthetic-password".into()),
        )
        .unwrap();
    let new = driver
        .connect(
            &server.root,
            "another-synthetic-user",
            Zeroizing::new("second-synthetic-password".into()),
        )
        .unwrap();
    assert_ne!(new.profile_id, old.profile_id);
    assert_eq!(new.actor_user_id, 8);
    // The pending old capture authenticates its bound credentials, observes the new actor,
    // and stops before POST instead of borrowing the newly selected profile.
    driver
        .deliver(&AtomicBool::new(false), &mut RetryAttempts::new())
        .unwrap();
    let spool = driver.spool.lock().unwrap();
    let destination = spool
        .capture_destinations(10)
        .unwrap()
        .into_iter()
        .find(|d| d.capture_id == old_capture)
        .unwrap();
    assert_eq!(destination.profile_id, Some(old.profile_id));
    assert_eq!(destination.error_code.as_deref(), Some("actor_mismatch"));
    assert_eq!(
        spool
            .active_connection_profile()
            .unwrap()
            .unwrap()
            .profile_id,
        new.profile_id
    );
    drop(spool);
    server.finish();
}
#[test]
fn failed_vault_store_preserves_active_profile_and_unassigned_captures() {
    struct RefusesStore;
    impl AppPasswordProvider for RefusesStore {
        fn load(&self, _: &str) -> DeliveryResult<Option<Zeroizing<String>>> {
            panic!("connect never loads saved secrets")
        }
        fn store(&self, _: &str, _: &str) -> DeliveryResult<()> {
            Err(DeliveryError::new("credential_unavailable"))
        }
        fn delete(&self, _: &str) -> DeliveryResult<()> {
            panic!("connect never deletes a credential")
        }
    }
    let server = Server::start(2, |r| auth(r).unwrap());
    let (_dir, driver, old) = setup(&server.root);
    driver
        .spool
        .lock()
        .unwrap()
        .select_connection_profile(None)
        .unwrap();
    let capture = driver
        .spool
        .lock()
        .unwrap()
        .save_text_capture("Synthetic unassigned capture")
        .unwrap();
    driver
        .spool
        .lock()
        .unwrap()
        .select_connection_profile(Some(&old.profile_id))
        .unwrap();
    let refusing = Driver {
        spool: Arc::clone(&driver.spool),
        passwords: RefusesStore,
        client: client(),
    };
    assert_eq!(
        refusing
            .connect(
                &server.root,
                "synthetic-user",
                Zeroizing::new("synthetic-password".into())
            )
            .unwrap_err()
            .code(),
        "credential_unavailable"
    );
    let spool = driver.spool.lock().unwrap();
    assert_eq!(
        spool
            .active_connection_profile()
            .unwrap()
            .unwrap()
            .profile_id,
        old.profile_id
    );
    assert!(
        spool
            .capture_destinations(10)
            .unwrap()
            .into_iter()
            .find(|d| d.capture_id == capture.capture_id)
            .unwrap()
            .profile_id
            .is_none()
    );
    drop(spool);
    server.finish();
}
#[test]
fn incomplete_receipt_retains_frozen_bytes_and_persisted_retry_deadline() {
    let server = Server::start(4, |r| {
        if let Some(auth) = auth(r) {
            return auth;
        }
        if r.method == "GET" {
            return reply(404, serde_json::json!({"code":"not_found"}));
        }
        let m: Manifest = serde_json::from_slice(&r.body).unwrap();
        reply(
            200,
            serde_json::json!({"protocol_version":1,"capture_id":m.capture_id,"request_digest":format!("{:x}",Sha256::digest(&r.body)),"state":"committed","note_id":55,"note_version":null,"missing_chunks":[],"replayed":false}),
        )
    });
    let (_dir, driver, _) = setup(&server.root);
    let capture = driver
        .spool
        .lock()
        .unwrap()
        .save_text_capture("Synthetic receipt ambiguity")
        .unwrap();
    driver
        .deliver(&AtomicBool::new(false), &mut RetryAttempts::new())
        .unwrap();
    let mut spool = driver.spool.lock().unwrap();
    let destination = spool.capture_destinations(10).unwrap().remove(0);
    assert_eq!(destination.state, "queued");
    assert_eq!(destination.error_code.as_deref(), Some("invalid_response"));
    assert!(destination.request_digest.is_some());
    assert!(destination.next_retry_at_ms.unwrap() > now_ms().unwrap());
    assert!(destination.note_id.is_none());
    assert!(spool.get_capture(&capture.capture_id).is_ok());
    assert!(spool.claim_capture_delivery().unwrap().is_none());
    drop(spool);
    server.finish();
}
#[test]
fn controller_worker_can_stop_without_any_credential_or_network_access() {
    struct NeverRead(Arc<std::sync::atomic::AtomicUsize>);
    impl AppPasswordProvider for NeverRead {
        fn load(&self, _: &str) -> DeliveryResult<Option<Zeroizing<String>>> {
            self.0.fetch_add(1, Ordering::SeqCst);
            Err(DeliveryError::new("credential_unavailable"))
        }
        fn store(&self, _: &str, _: &str) -> DeliveryResult<()> {
            panic!("worker never stores credentials")
        }
        fn delete(&self, _: &str) -> DeliveryResult<()> {
            panic!("worker never deletes credentials")
        }
    }
    let dir = tempfile::tempdir().unwrap();
    let mut spool = Spool::open(
        dir.path().join("vault/spool.sqlite3"),
        TestKeyProvider::new([91; 32]),
    )
    .unwrap();
    spool
        .save_text_capture("Synthetic unassigned capture")
        .unwrap();
    let spool = Arc::new(Mutex::new(spool));
    let reads = Arc::new(std::sync::atomic::AtomicUsize::new(0));
    let controller =
        CaptureDeliveryController::start(Arc::clone(&spool), NeverRead(Arc::clone(&reads)));
    controller.wake();
    thread::sleep(Duration::from_millis(10));
    controller.stop();
    assert_eq!(reads.load(Ordering::SeqCst), 0);
    let destinations = spool.lock().unwrap().capture_destinations(10).unwrap();
    assert_eq!(destinations[0].state, "protected_local");
    assert!(destinations[0].profile_id.is_none());
}
#[test]
fn capabilities_require_upgrade_and_agree_with_the_authenticated_actor() {
    let mut incompatible = caps(7);
    incompatible["chunk_bytes"] = serde_json::json!(512);
    for (status, capabilities, expected) in [
        (404, serde_json::json!({}), "upgrade_required"),
        (426, serde_json::json!({}), "upgrade_required"),
        (200, incompatible, "upgrade_required"),
        (200, caps(8), "actor_mismatch"),
    ] {
        let server = Server::start(2, move |r| {
            if r.path.ends_with("/wp/v2/users/me") {
                reply(200, serde_json::json!({"id":7}))
            } else {
                reply(status, capabilities.clone())
            }
        });
        let (_dir, driver, _) = setup(&server.root);
        let error = driver
            .connect(
                &server.root,
                "synthetic-user",
                Zeroizing::new("synthetic-password".into()),
            )
            .unwrap_err();
        assert_eq!(error.code(), expected);
        server.finish();
    }
}
#[test]
fn error_status_survives_an_oversized_optional_body() {
    let server = Server::start(1, |_| Reply {
        status: 401,
        body: Vec::new(),
        extra: format!("X-Synthetic-Unused: {}\r\n", 1),
        drop_response: false,
    });
    let (_dir, driver, _) = setup(&server.root);
    assert_eq!(
        driver
            .connect(
                &server.root,
                "synthetic-user",
                Zeroizing::new("synthetic-password".into())
            )
            .unwrap_err()
            .code(),
        "authentication_required"
    );
    server.finish();
    // Inspect the bounded reader directly: the header can advertise an excessive body,
    // but an authentication failure remains authoritative without consuming any of it.
    let listener = TcpListener::bind("127.0.0.1:0").unwrap();
    let address = listener.local_addr().unwrap();
    let server = thread::spawn(move || {
        let (mut stream, _) = listener.accept().unwrap();
        stream
            .set_read_timeout(Some(Duration::from_secs(2)))
            .unwrap();
        let _ = read_request(&mut stream);
        write!(
            stream,
            "HTTP/1.1 413 Synthetic\r\nContent-Length: {}\r\nConnection: close\r\n\r\n",
            MAX_JSON + 1
        )
        .unwrap();
    });
    let response = request(
        &client().unwrap(),
        Method::GET,
        Url::parse(&format!("http://{address}/synthetic")).unwrap(),
        ("synthetic-user", "synthetic-password"),
        None,
        None,
        "application/json",
    )
    .unwrap();
    let (status, body, retry) = read_response(response).unwrap();
    assert!(body.is_empty());
    assert_eq!(
        http_error(status, &body, retry).code(),
        "permanent_oversize"
    );
    server.join().unwrap();
}
#[test]
fn full_sixty_four_kibibytes_of_unicode_text_is_never_truncated() {
    let (_dir, driver, _) = setup("https://example.invalid/wp-json/pandatask/v1/");
    let mut pending = text_pending(include_str!("../../contracts/text-v1.json"));
    pending.capture.text = "🐼".repeat(16384);
    assert_eq!(pending.capture.text.len(), 65536);
    let manifest = driver.build_manifest(&pending).unwrap();
    let bytes = serde_json::to_vec(&manifest).unwrap();
    assert!(bytes.len() < MAX_JSON);
    let roundtrip: Manifest = serde_json::from_slice(&bytes).unwrap();
    assert_eq!(roundtrip.text, pending.capture.text);
}
fn accept_text_locally(driver: &TestDriver, profile: &ConnectionProfile) -> String {
    let id = driver
        .spool
        .lock()
        .unwrap()
        .save_text_capture("Synthetic accepted Note")
        .unwrap()
        .capture_id;
    let pending = driver
        .spool
        .lock()
        .unwrap()
        .claim_capture_delivery()
        .unwrap()
        .unwrap();
    assert_eq!(pending.capture.receipt.capture_id, id);
    let bytes = serde_json::to_vec(&driver.build_manifest(&pending).unwrap()).unwrap();
    let mut spool = driver.spool.lock().unwrap();
    let digest = spool
        .freeze_capture_request(&id, &profile.profile_id, &bytes)
        .unwrap();
    spool
        .complete_capture_delivery(&id, &profile.profile_id, &digest, 55, 3)
        .unwrap();
    id
}
#[test]
fn accepted_note_lookup_uses_bound_actor_and_projected_server_route() {
    let server = Server::start(3, |r| {
        if let Some(auth) = auth(r) {
            return auth;
        }
        assert_eq!(r.method, "GET");
        assert_eq!(
            r.path,
            "/sub/wp-json/pandatask/v1/notes/55?_fields=note.frontend_url"
        );
        assert!(
            r.headers
                .to_ascii_lowercase()
                .contains("authorization: basic ")
        );
        // Synthetic transport is HTTP-only; the strict same-origin HTTPS gate
        // still applies after the authenticated route has been verified.
        reply(
            200,
            serde_json::json!({"note":{"frontend_url":"https://example.invalid/accepted-note"}}),
        )
    });
    let (_dir, driver, profile) = setup(&server.root);
    let id = accept_text_locally(&driver, &profile);
    assert_eq!(
        driver.accepted_note_url(&id).unwrap_err().code(),
        "note_link_unavailable"
    );
    assert_eq!(
        driver
            .spool
            .lock()
            .unwrap()
            .destination_for_capture(&id)
            .unwrap()
            .state,
        "accepted"
    );
    server.finish();
}
#[test]
fn queued_unknown_and_invalid_captures_have_no_note_link_or_network() {
    let (_dir, driver, _) = setup("https://example.invalid/wp-json/pandatask/v1/");
    let queued = driver
        .spool
        .lock()
        .unwrap()
        .save_text_capture("Synthetic queued Note")
        .unwrap();
    for id in [
        queued.capture_id.as_str(),
        "0199a000-0000-7000-8000-000000000099",
        "invalid",
    ] {
        assert_eq!(
            driver.accepted_note_url(id).unwrap_err().code(),
            "note_link_unavailable"
        );
    }
    assert_eq!(
        CaptureDeliveryController::local_only()
            .accepted_note_url(&queued.capture_id)
            .unwrap_err()
            .code(),
        "transport_unavailable"
    );
}
#[test]
fn accepted_note_lookup_refuses_a_changed_authenticated_actor() {
    let server = Server::start(1, |_| reply(200, serde_json::json!({"id":8})));
    let (_dir, driver, profile) = setup(&server.root);
    let id = accept_text_locally(&driver, &profile);
    assert_eq!(
        driver.accepted_note_url(&id).unwrap_err().code(),
        "actor_mismatch"
    );
    assert_eq!(server.finish().len(), 1);
}
#[test]
fn accepted_note_lookup_has_fixed_error_for_missing_or_null_link() {
    for response in [
        serde_json::json!({"note":{"frontend_url":null}}),
        serde_json::json!({"note":{}}),
    ] {
        let server = Server::start(3, move |r| {
            auth(r).unwrap_or_else(|| reply(200, response.clone()))
        });
        let (_dir, driver, profile) = setup(&server.root);
        let id = accept_text_locally(&driver, &profile);
        assert_eq!(
            driver.accepted_note_url(&id).unwrap_err().code(),
            "note_link_unavailable"
        );
        server.finish();
    }
}
#[test]
fn accepted_note_url_requires_https_canonical_same_origin_and_no_credentials() {
    let root = Url::parse("https://example.invalid/sub/wp-json/pandatask/v1/").unwrap();
    for value in [
        None,
        Some(""),
        Some("https://user:password@example.invalid/note"),
        Some("https://@example.invalid/note"),
        Some("http://example.invalid/note"),
        Some("https://foreign.invalid/note"),
        Some("https://example.invalid:444/note"),
        Some("https://example.invalid%2eforeign.invalid/note"),
        Some("https://example.invalid%40foreign.invalid/note"),
        Some("https://example.invalid/line\nbreak"),
        Some(" https://example.invalid/note"),
        Some("/relative-note"),
    ] {
        assert_eq!(
            verified_note_link(&root, value).unwrap_err().code(),
            "note_link_unavailable"
        );
    }
    for value in [
        "https://example.invalid/accepted-note",
        "https://EXAMPLE.invalid:443/note",
        "https://%65xample.invalid/note",
        "https://example.invalid/note/%2F%3F?q=%26#part",
    ] {
        let link = verified_note_link(&root, Some(value)).unwrap();
        assert_eq!(link.origin(), root.origin());
        assert_eq!(link.scheme(), "https");
    }
    assert_eq!(
        verified_note_link(
            &root,
            Some("https://example.invalid/note/%2F%3F?q=%26#part")
        )
        .unwrap()
        .as_str(),
        "https://example.invalid/note/%2F%3F?q=%26#part"
    );
}

#[test]
fn quoted_selection_wire_preserves_body_and_requires_capabilities_before_freeze() {
    use crate::capture::SourceObservationQuote;
    for primary in [false, true] {
        let server = Server::start(2, |r| auth(r).unwrap());
        let (_dir, driver, _) = setup(&server.root);
        driver
            .spool
            .lock()
            .unwrap()
            .save_text_capture("Edited body")
            .unwrap();
        let mut pending = driver
            .spool
            .lock()
            .unwrap()
            .claim_capture_delivery()
            .unwrap()
            .unwrap();
        let mut source = if primary {
            SourceObservationCapture::desktop_primary_selection(
                SourceCaptureAction::Save,
                123,
                Some("Foreground app".into()),
                None,
            )
        } else {
            SourceObservationCapture::desktop_accessibility_selection(
                SourceCaptureAction::Save,
                123,
                Some("Synthetic Reader".into()),
                None,
            )
        };
        source.source.quote = Some(SourceObservationQuote {
            exact: "  Original selected passage\n".into(),
        });
        pending.capture.source_observation = Some(source);
        let manifest = driver.build_manifest(&pending).unwrap();
        assert_eq!(manifest.text, "Edited body");
        let observation = manifest.observation.as_ref().unwrap();
        assert_eq!(
            observation.method,
            if primary { "primary" } else { "accessibility" }
        );
        assert_eq!(
            observation.excerpt.as_deref(),
            Some("  Original selected passage\n")
        );
        let error = driver
            .deliver_pending(&pending, &AtomicBool::new(false))
            .unwrap_err();
        assert_eq!(error.code(), "upgrade_required");
        let destinations = driver
            .spool
            .lock()
            .unwrap()
            .capture_destinations(10)
            .unwrap();
        assert!(destinations[0].request_digest.is_none());
        assert!(pending.manifest.is_none());
        assert_eq!(server.finish().len(), 2);
        let mut supported = caps(7);
        supported["source_excerpts"] = serde_json::json!(true);
        supported["max_quoted_manifest_bytes"] = serde_json::json!(MAX_QUOTED_MANIFEST);
        assert_eq!(
            verify_source_features(
                &supported,
                SourceFeatures::from_observation(manifest.observation.as_ref())
            )
            .is_ok(),
            !primary
        );
        supported["primary_context"] = serde_json::json!(true);
        assert!(
            verify_source_features(
                &supported,
                SourceFeatures::from_observation(manifest.observation.as_ref())
            )
            .is_ok()
        );
        supported["max_quoted_manifest_bytes"] = serde_json::json!(131072);
        assert!(
            verify_source_features(
                &supported,
                SourceFeatures::from_observation(manifest.observation.as_ref())
            )
            .is_err()
        );
    }
    assert!(verify_source_features(&caps(7), SourceFeatures::default()).is_ok());
}

#[test]
fn quoted_manifest_limits_validate_shape_and_keep_legacy_frozen_bytes() {
    let (_dir, driver, _) = setup("https://example.invalid/wp-json/pandatask/v1/");
    let pending = text_pending(include_str!("../../contracts/text-v1.json"));
    let mut m = driver.build_manifest(&pending).unwrap();
    let mut o: Observation = serde_json::from_value(serde_json::json!({
        "version":1,"method":"primary","observed_at_ms":123,"producer":"pandatask-capture",
        "producer_version":"0.1.9","application":null,"window":null,"document_title":null,
        "document_uri":null,"file_locator":null,"excerpt":"original"
    }))
    .unwrap();
    o.excerpt = Some("\n".repeat(65536));
    m.text = "\t".repeat(65535) + "a";
    m.observation = Some(o);
    assert!(validate_manifest(&m).is_err()); // A blank quote is never captured evidence.
    m.observation.as_mut().unwrap().excerpt = Some("\n".repeat(65535) + "x");
    let bytes = serde_json::to_vec(&m).unwrap();
    assert!(bytes.len() > MAX_JSON && bytes.len() < MAX_QUOTED_MANIFEST);
    assert!(is_quoted_manifest(&bytes));
    for method in ["paste", "legacy_import"] {
        m.observation.as_mut().unwrap().method = method.into();
        assert!(validate_manifest(&m).is_err());
        assert!(!is_quoted_manifest(&serde_json::to_vec(&m).unwrap()));
    }
    m.observation.as_mut().unwrap().method = "primary".into();
    m.observation.as_mut().unwrap().excerpt = None;
    assert!(validate_manifest(&m).is_err());
    m.observation.as_mut().unwrap().method = "accessibility".into();
    assert!(validate_manifest(&m).is_ok());
    m.observation.as_mut().unwrap().excerpt = Some("x".repeat(65537));
    assert!(validate_manifest(&m).is_err());
}

#[test]
fn legacy_frozen_request_does_not_borrow_new_quote_requirements() {
    let server = Server::start(4, |r| {
        if let Some(auth) = auth(r) {
            return auth;
        }
        if r.method == "GET" {
            return reply(404, serde_json::json!({"code":"not_found"}));
        }
        assert!(r.path.ends_with("/captures"));
        let manifest: Manifest = serde_json::from_slice(&r.body).unwrap();
        assert!(manifest.observation.is_none());
        receipt(
            &manifest.capture_id,
            &format!("{:x}", Sha256::digest(&r.body)),
            "committed",
            serde_json::json!([]),
        )
    });
    let (_dir, driver, profile) = setup(&server.root);
    let id = driver
        .spool
        .lock()
        .unwrap()
        .save_text_capture("Legacy frozen body")
        .unwrap()
        .capture_id;
    let mut pending = driver
        .spool
        .lock()
        .unwrap()
        .claim_capture_delivery()
        .unwrap()
        .unwrap();
    let bytes = serde_json::to_vec(&driver.build_manifest(&pending).unwrap()).unwrap();
    driver
        .spool
        .lock()
        .unwrap()
        .freeze_capture_request(&id, &profile.profile_id, &bytes)
        .unwrap();
    pending.manifest = Some(Zeroizing::new(bytes));
    let mut source = SourceObservationCapture::desktop_primary_selection(
        SourceCaptureAction::Save,
        123,
        None,
        None,
    );
    source.source.quote = Some(crate::capture::SourceObservationQuote {
        exact: "New local quote not in frozen request".into(),
    });
    pending.capture.source_observation = Some(source);
    driver
        .deliver_pending(&pending, &AtomicBool::new(false))
        .unwrap();
    assert_eq!(server.finish().len(), 4);
}

#[test]
fn edited_quoted_draft_is_delivered_with_independent_excerpt_and_digest() {
    let server = Server::start(4, |r| {
        if r.path.ends_with("/capture-capabilities") {
            let mut capabilities = caps(7);
            capabilities["source_excerpts"] = serde_json::json!(true);
            capabilities["primary_context"] = serde_json::json!(true);
            capabilities["max_quoted_manifest_bytes"] = serde_json::json!(MAX_QUOTED_MANIFEST);
            return reply(200, capabilities);
        }
        if let Some(auth) = auth(r) {
            return auth;
        }
        if r.method == "GET" {
            return reply(404, serde_json::json!({"code":"not_found"}));
        }
        let manifest: Manifest = serde_json::from_slice(&r.body).unwrap();
        let observed = manifest.observation.as_ref().unwrap();
        assert_eq!(observed.method, "primary");
        assert_eq!(
            observed.excerpt.as_deref(),
            Some("Original selected passage")
        );
        assert_eq!(
            manifest.text,
            "“Original selected passage”\n\n--- Reader (source unverified)\n\nA comment."
        );
        receipt(
            &manifest.capture_id,
            &format!("{:x}", Sha256::digest(&r.body)),
            "committed",
            serde_json::json!([]),
        )
    });
    let (_dir, driver, _) = setup(&server.root);
    {
        let mut spool = driver.spool.lock().unwrap();
        let draft = spool.load_ordinary_draft().unwrap();
        let mut source = SourceObservationCapture::desktop_primary_selection(
            SourceCaptureAction::Save,
            123,
            Some("Reader".into()),
            None,
        );
        source.source.quote = Some(crate::capture::SourceObservationQuote {
            exact: "Original selected passage".into(),
        });
        let draft = spool
            .stage_selection_in_ordinary_draft(
                &draft.draft_id,
                draft.revision,
                "Original selected passage",
                Some(source),
            )
            .unwrap();
        let draft = spool
            .update_ordinary_draft(
                &draft.draft_id,
                draft.revision,
                &(draft.text + "A comment."),
                None,
                None,
                None,
                None,
            )
            .unwrap();
        spool
            .commit_ordinary_draft(&draft.draft_id, draft.revision)
            .unwrap();
    }
    assert!(
        driver
            .deliver(&AtomicBool::new(false), &mut RetryAttempts::new())
            .unwrap()
    );
    assert_eq!(server.finish().len(), 4);
}

#[test]
fn o11_user_agent_and_default_producer_version_use_package_version() {
    let server = Server::start(2, |r| auth(r).unwrap());
    let (_dir, driver, _) = setup(&server.root);
    driver
        .connect(
            &server.root,
            "synthetic-user",
            Zeroizing::new("synthetic-password".into()),
        )
        .unwrap();
    let requests = server.finish();
    let expected_agent = format!("PandataskCapture{}", env!("CARGO_PKG_VERSION"));
    assert!(
        requests[0]
            .headers
            .to_ascii_lowercase()
            .contains(&expected_agent.to_ascii_lowercase()),
        "user agent must carry the package version: {}",
        requests[0].headers
    );
    let mut pending = text_pending(include_str!("../../contracts/text-v1.json"));
    pending.capture.browser_selection = Some(crate::capture::BrowserSelectionCapture {
        action: crate::capture::BrowserCaptureAction::SaveSelection,
        selection_text: "Synthetic browser selection".into(),
        quote_prefix: None,
        quote_suffix: None,
        page_url: Some("https://example.test/page".into()),
        title: Some("Synthetic title".into()),
        frame_url: None,
        producer: crate::capture::BrowserProducer::Firefox,
        extension_id: "synthetic".into(),
        method: crate::capture::BrowserCaptureMethod::WebextensionContextMenu,
    });
    let manifest = driver.build_manifest(&pending).unwrap();
    assert_eq!(
        manifest.observation.unwrap().producer_version,
        env!("CARGO_PKG_VERSION")
    );
}

#[test]
fn o11_unmapped_4xx_is_terminal_request_rejected() {
    for status in [404_u16, 405, 422, 428] {
        let error = http_error(status, b"{}", None);
        assert_eq!(error.code(), "request_rejected", "status {status}");
        assert_eq!(error.retry_seconds, None, "status {status}");
    }
    let server = Server::start(4, |r| {
        if let Some(auth) = auth(r) {
            return auth;
        }
        if r.method == "GET" {
            return reply(404, serde_json::json!({"code":"not_found"}));
        }
        assert!(r.path.ends_with("/captures"));
        reply(422, serde_json::json!({"code":"invalid_capture"}))
    });
    let (_dir, driver, _) = setup(&server.root);
    driver
        .spool
        .lock()
        .unwrap()
        .save_text_capture("Synthetic rejected capture")
        .unwrap();
    driver
        .deliver(&AtomicBool::new(false), &mut RetryAttempts::new())
        .unwrap();
    let mut spool = driver.spool.lock().unwrap();
    let destination = spool.capture_destinations(10).unwrap().remove(0);
    assert_eq!(destination.state, "needs_attention");
    assert_eq!(destination.error_code.as_deref(), Some("request_rejected"));
    assert_eq!(destination.next_retry_at_ms, None);
    assert!(spool.claim_capture_delivery().unwrap().is_none());
    drop(spool);
    assert_eq!(server.finish().len(), 4);
}

#[test]
fn o11_failed_password_store_for_new_profile_leaves_no_profile_row() {
    struct RefusesStore;
    impl AppPasswordProvider for RefusesStore {
        fn load(&self, _: &str) -> DeliveryResult<Option<Zeroizing<String>>> {
            panic!("connect never loads saved secrets")
        }
        fn store(&self, _: &str, _: &str) -> DeliveryResult<()> {
            Err(DeliveryError::new("credential_unavailable"))
        }
        fn delete(&self, _: &str) -> DeliveryResult<()> {
            panic!("connect never deletes a credential")
        }
    }
    let (_dir, driver, old) = setup("https://example.invalid/wp-json/pandatask/v1/");
    let refusing = Driver {
        spool: Arc::clone(&driver.spool),
        passwords: RefusesStore,
        client: client(),
    };
    // A different REST root (different port) is a new profile for actor 7.
    let other = Server::start(2, |r| auth(r).unwrap());
    assert_eq!(
        refusing
            .connect(
                &other.root,
                "synthetic-user",
                Zeroizing::new("synthetic-password".into())
            )
            .unwrap_err()
            .code(),
        "credential_unavailable"
    );
    let spool = driver.spool.lock().unwrap();
    let profiles = spool.connection_profiles().unwrap();
    assert_eq!(profiles.len(), 1);
    assert_eq!(profiles[0].profile_id, old.profile_id);
    drop(spool);
    other.finish();
}

#[test]
fn o11_retry_attempts_evict_oldest_entry_at_the_bound() {
    let mut attempts = RetryAttempts::new();
    for index in 0..=MAX_TRACKED_ATTEMPTS {
        assert_eq!(attempts.record_failure(&format!("capture-{index}")), 0);
    }
    assert_eq!(attempts.counts.len(), MAX_TRACKED_ATTEMPTS);
    assert!(!attempts.counts.contains_key("capture-0"));
    assert_eq!(attempts.counts.get("capture-1"), Some(&1));
    assert_eq!(attempts.record_failure("capture-1"), 1);
    assert_eq!(attempts.counts.get("capture-1"), Some(&2));
    assert_eq!(attempts.record_failure("capture-new"), 0);
    assert!(!attempts.counts.contains_key("capture-1"));
    assert_eq!(attempts.counts.get("capture-new"), Some(&1));
    assert_eq!(attempts.counts.len(), MAX_TRACKED_ATTEMPTS);
    attempts.remove("capture-new");
    assert!(!attempts.counts.contains_key("capture-new"));
}

#[test]
fn o11_stop_without_waiting_does_not_wait_for_inflight_request() {
    let server = Server::start(1, |r| {
        thread::sleep(Duration::from_secs(3));
        auth(r).unwrap()
    });
    let dir = tempfile::tempdir().unwrap();
    let mut spool = Spool::open(
        dir.path().join("vault/spool.sqlite3"),
        TestKeyProvider::new([97; 32]),
    )
    .unwrap();
    let profile = spool
        .save_connection_profile(&server.root, 7, "synthetic-user")
        .unwrap();
    spool
        .select_connection_profile(Some(&profile.profile_id))
        .unwrap();
    let passwords = Passwords::default();
    passwords
        .store(&profile.profile_id, "synthetic-password")
        .unwrap();
    spool
        .save_text_capture("Synthetic capture in flight at quit")
        .unwrap();
    let controller = CaptureDeliveryController::start(Arc::new(Mutex::new(spool)), passwords);
    controller.wake();
    thread::sleep(Duration::from_millis(500));
    let started = Instant::now();
    controller.stop_without_waiting();
    assert!(
        started.elapsed() < Duration::from_millis(1500),
        "quit stop must abandon the in-flight request instead of joining it"
    );
    drop(controller);
    server.finish();
}

fn caps_with_capture_features(actor: u64) -> serde_json::Value {
    let mut capabilities = caps(actor);
    capabilities["capture_titles"] = serde_json::json!(true);
    capabilities["capture_client_names"] = serde_json::json!(true);
    capabilities["capture_markdown"] = serde_json::json!(true);
    capabilities["capture_task_kinds"] = serde_json::json!(["text", "selection", "screenshot"]);
    capabilities
}

fn save_ordinary_capture(
    driver: &TestDriver,
    text: &str,
    title: Option<&str>,
    destination: Option<CaptureDestinationKind>,
) -> String {
    let mut spool = driver.spool.lock().unwrap();
    let draft = spool.load_ordinary_draft().unwrap();
    let draft = spool
        .update_ordinary_draft(
            &draft.draft_id,
            0,
            text,
            None,
            title.map(str::to_owned),
            destination,
            None,
        )
        .unwrap();
    spool
        .commit_ordinary_draft(&draft.draft_id, draft.revision)
        .unwrap()
        .receipt
        .capture_id
}

fn save_markdown_capture(driver: &TestDriver, text: &str) -> String {
    let mut spool = driver.spool.lock().unwrap();
    let draft = spool.load_ordinary_draft().unwrap();
    let draft = spool
        .update_ordinary_draft(
            &draft.draft_id,
            0,
            text,
            None,
            None,
            None,
            Some(CaptureContentFormat::Markdown),
        )
        .unwrap();
    spool
        .commit_ordinary_draft(&draft.draft_id, draft.revision)
        .unwrap()
        .receipt
        .capture_id
}

#[test]
fn capture_metadata_fixtures_preserve_exact_wire_bytes_and_hashes() {
    let (_dir, driver, _) = setup("https://example.invalid/wp-json/pandatask/v1/");
    for (fixture, expected_hash) in [
        (
            include_str!("../../contracts/titled-note-v1.json").trim_end(),
            "78ce989e6fec715eb2d828f2dcd9d05a8c2ed5451bc44106c3e3454d5d5164ed",
        ),
        (
            include_str!("../../contracts/text-task-v1.json").trim_end(),
            "46befd9cc1e5ce556ded57c6b4724ac90d6fbd97ea4ea3c973e387d2bb3f9a00",
        ),
        (
            include_str!("../../contracts/markdown-note-v1.json").trim_end(),
            "28d46636b9b6d57239f47010c1e5b589eaee411692681dc74e9064eb4f4c4e56",
        ),
    ] {
        let pending = text_pending(fixture);
        let bytes = serde_json::to_vec(&driver.build_manifest(&pending).unwrap()).unwrap();
        assert_eq!(String::from_utf8(bytes.clone()).unwrap(), fixture);
        assert_eq!(
            format!("{:x}", Sha256::digest(&bytes)),
            expected_hash,
            "fixture hash drifted"
        );
    }
    let screenshot = include_str!("../../contracts/screenshot-task-v1.json").trim_end();
    let screenshot_manifest: Manifest = serde_json::from_str(screenshot).unwrap();
    validate_manifest(&screenshot_manifest).unwrap();
    let bytes = serde_json::to_vec(&screenshot_manifest).unwrap();
    assert_eq!(String::from_utf8(bytes.clone()).unwrap(), screenshot);
    assert_eq!(
        format!("{:x}", Sha256::digest(&bytes)),
        "b3478d5ed43f9b50bc202b114be0e9b0aff6d57e381f6b57f1705a9b2852c182",
        "fixture hash drifted"
    );
}

#[test]
fn manifest_metadata_validation_bounds_labels_and_task_requirements() {
    let mut manifest: Manifest =
        serde_json::from_str(include_str!("../../contracts/text-task-v1.json")).unwrap();
    assert!(validate_manifest(&manifest).is_ok());
    let longest_title = "é".repeat(MAX_CAPTURE_TITLE_CHARS);
    let longest_name = "é".repeat(MAX_CLIENT_NAME_CHARS);
    manifest.title = Some(longest_title.clone());
    manifest.client_name = Some(longest_name.clone());
    assert!(validate_manifest(&manifest).is_ok());
    for invalid in [
        String::new(),
        "  ".into(),
        "line\nbreak".into(),
        "control\u{0002}".into(),
        "x".repeat(MAX_CAPTURE_TITLE_CHARS + 1),
    ] {
        manifest.title = Some(invalid);
        assert_eq!(
            validate_manifest(&manifest).unwrap_err().code(),
            "unsupported_capture"
        );
    }
    manifest.title = Some("Synthetic title".into());
    for invalid in [
        String::new(),
        " \t".into(),
        "line\rbreak".into(),
        "x".repeat(MAX_CLIENT_NAME_CHARS + 1),
    ] {
        manifest.client_name = Some(invalid);
        assert_eq!(
            validate_manifest(&manifest).unwrap_err().code(),
            "unsupported_capture"
        );
    }
    manifest.client_name = Some("Synthetic laptop".into());

    let mut annotation: Manifest =
        serde_json::from_str(include_str!("../../contracts/text-v1.json")).unwrap();
    annotation.kind = "annotation".into();
    annotation.parent_capture_id = Some("0199a000-0000-7000-8000-000000000090".into());
    annotation.parent_note_version = Some(1);
    assert!(validate_manifest(&annotation).is_ok());
    for (title, destination, client_name) in [
        (Some("Title".into()), None, None),
        (None, Some(CaptureDestinationKind::Task), None),
        (None, None, Some("Synthetic laptop".into())),
    ] {
        let mut invalid = annotation.clone();
        invalid.title = title;
        invalid.destination = destination;
        invalid.client_name = client_name;
        assert_eq!(
            validate_manifest(&invalid).unwrap_err().code(),
            "unsupported_capture"
        );
    }
    let mut markdown_annotation = annotation.clone();
    markdown_annotation.content_format = Some(CaptureContentFormat::Markdown);
    assert_eq!(
        validate_manifest(&markdown_annotation).unwrap_err().code(),
        "unsupported_capture"
    );

    manifest.kind = "audio".into();
    manifest.destination = Some(CaptureDestinationKind::Task);
    assert_eq!(
        validate_manifest(&manifest).unwrap_err().code(),
        "unsupported_capture"
    );

    let mut screenshot: Manifest =
        serde_json::from_str(include_str!("../../contracts/screenshot-task-v1.json")).unwrap();
    screenshot.title = None;
    screenshot.text = " \n\t".into();
    assert_eq!(
        validate_manifest(&screenshot).unwrap_err().code(),
        "unsupported_capture"
    );
    screenshot.destination = None;
    assert!(validate_manifest(&screenshot).is_ok());
    screenshot.text = "Fallback name".into();
    screenshot.destination = Some(CaptureDestinationKind::Task);
    assert!(validate_manifest(&screenshot).is_ok());
    screenshot.content_format = Some(CaptureContentFormat::Markdown);
    screenshot.text = " \n\t".into();
    assert_eq!(
        validate_manifest(&screenshot).unwrap_err().code(),
        "unsupported_capture"
    );
}

#[test]
fn receipt_shapes_require_task_id_only_for_tasks_and_match_the_made_object() {
    let digest = "a".repeat(64);
    let note: Manifest =
        serde_json::from_str(include_str!("../../contracts/text-v1.json")).unwrap();
    let text_task: Manifest =
        serde_json::from_str(include_str!("../../contracts/text-task-v1.json")).unwrap();
    let screenshot_task: Manifest =
        serde_json::from_str(include_str!("../../contracts/screenshot-task-v1.json")).unwrap();
    let parse = |value: serde_json::Value| serde_json::from_value::<Receipt>(value).unwrap();

    let note_receipt = parse(serde_json::json!({
        "protocol_version":1,"capture_id":note.capture_id,"request_digest":digest,
        "state":"committed","note_id":55,"note_version":2,
        "missing_chunks":[],"replayed":false
    }));
    assert!(note_receipt.validate(&note, &digest).is_ok());
    for extra in [serde_json::json!(null), serde_json::json!(7)] {
        let invalid = parse(serde_json::json!({
            "protocol_version":1,"capture_id":note.capture_id,"request_digest":digest,
            "state":"committed","note_id":55,"note_version":2,"task_id":extra,
            "missing_chunks":[],"replayed":false
        }));
        assert!(invalid.validate(&note, &digest).is_err());
    }

    let task_uploading = parse(serde_json::json!({
        "protocol_version":1,"capture_id":text_task.capture_id,"request_digest":digest,
        "state":"uploading","note_id":null,"note_version":null,"task_id":null,
        "missing_chunks":[],"replayed":false
    }));
    assert!(task_uploading.validate(&text_task, &digest).is_ok());
    let task_committed = parse(serde_json::json!({
        "protocol_version":1,"capture_id":text_task.capture_id,"request_digest":digest,
        "state":"committed","note_id":null,"note_version":null,"task_id":7,
        "missing_chunks":[],"replayed":false
    }));
    assert!(task_committed.validate(&text_task, &digest).is_ok());
    for invalid in [
        serde_json::json!({"protocol_version":1,"capture_id":text_task.capture_id,"request_digest":digest,"state":"uploading","note_id":null,"note_version":null,"missing_chunks":[],"replayed":false}),
        serde_json::json!({"protocol_version":1,"capture_id":text_task.capture_id,"request_digest":digest,"state":"uploading","note_id":null,"note_version":null,"task_id":7,"missing_chunks":[],"replayed":false}),
        serde_json::json!({"protocol_version":1,"capture_id":text_task.capture_id,"request_digest":digest,"state":"committed","note_id":null,"note_version":null,"task_id":null,"missing_chunks":[],"replayed":false}),
        serde_json::json!({"protocol_version":1,"capture_id":text_task.capture_id,"request_digest":digest,"state":"committed","note_id":55,"note_version":1,"task_id":7,"missing_chunks":[],"replayed":false}),
        serde_json::json!({"protocol_version":1,"capture_id":text_task.capture_id,"request_digest":digest,"state":"committed","note_id":null,"note_version":null,"task_id":0,"missing_chunks":[],"replayed":false}),
    ] {
        let receipt = parse(invalid);
        assert!(receipt.validate(&text_task, &digest).is_err());
    }

    let screenshot_uploading = parse(serde_json::json!({
        "protocol_version":1,"capture_id":screenshot_task.capture_id,"request_digest":digest,
        "state":"uploading","note_id":null,"note_version":null,"task_id":null,
        "missing_chunks":[{"asset_id":screenshot_task.assets[0].asset_id,"indices":[0]}],"replayed":false
    }));
    assert!(
        screenshot_uploading
            .validate(&screenshot_task, &digest)
            .is_ok()
    );
    let screenshot_committed = parse(serde_json::json!({
        "protocol_version":1,"capture_id":screenshot_task.capture_id,"request_digest":digest,
        "state":"committed","note_id":55,"note_version":2,"task_id":9,
        "missing_chunks":[],"replayed":false
    }));
    assert!(
        screenshot_committed
            .validate(&screenshot_task, &digest)
            .is_ok()
    );
    for invalid in [
        serde_json::json!({"protocol_version":1,"capture_id":screenshot_task.capture_id,"request_digest":digest,"state":"committed","note_id":null,"note_version":null,"task_id":9,"missing_chunks":[],"replayed":false}),
        serde_json::json!({"protocol_version":1,"capture_id":screenshot_task.capture_id,"request_digest":digest,"state":"committed","note_id":55,"note_version":2,"task_id":null,"missing_chunks":[],"replayed":false}),
        serde_json::json!({"protocol_version":1,"capture_id":screenshot_task.capture_id,"request_digest":digest,"state":"committed","note_id":55,"note_version":2,"missing_chunks":[],"replayed":false}),
    ] {
        let receipt = parse(invalid);
        assert!(receipt.validate(&screenshot_task, &digest).is_err());
    }
}

#[test]
fn unsupported_title_or_task_waits_an_hour_and_leaves_after_upgrade() {
    let updated = Arc::new(AtomicBool::new(false));
    let flag = Arc::clone(&updated);
    let server = Server::start(6, move |r| {
        if r.path.ends_with("/wp/v2/users/me") {
            return reply(200, serde_json::json!({"id": 7}));
        }
        if r.path.ends_with("/capture-capabilities") {
            return reply(
                200,
                if flag.load(Ordering::SeqCst) {
                    caps_with_capture_features(7)
                } else {
                    caps(7)
                },
            );
        }
        if r.method == "GET" {
            return reply(404, serde_json::json!({"code": "not_found"}));
        }
        let manifest: Manifest = serde_json::from_slice(&r.body).unwrap();
        assert_eq!(manifest.title.as_deref(), Some("Synthetic title"));
        reply(
            200,
            serde_json::json!({
                "protocol_version":1,
                "capture_id":manifest.capture_id,
                "request_digest":format!("{:x}",Sha256::digest(&r.body)),
                "state":"committed","note_id":66,"note_version":2,
                "missing_chunks":[],"replayed":false
            }),
        )
    });
    let (_dir, driver, _) = setup(&server.root);
    let id = save_ordinary_capture(
        &driver,
        "Synthetic titled capture",
        Some("Synthetic title"),
        None,
    );
    let before = now_ms().unwrap();
    driver
        .deliver(&AtomicBool::new(false), &mut RetryAttempts::new())
        .unwrap();
    let after = now_ms().unwrap();
    {
        let spool = driver.spool.lock().unwrap();
        let destination = spool.capture_destinations(10).unwrap().remove(0);
        assert_eq!(destination.capture_id, id);
        assert_eq!(destination.state, "queued");
        assert_eq!(destination.error_code.as_deref(), Some("upgrade_required"));
        assert!(destination.request_digest.is_none());
        let retry_at = destination.next_retry_at_ms.expect("hour retry");
        assert!(retry_at >= before + 3_600_000 && retry_at <= after + 3_600_000);
        assert!(spool.get_capture(&id).is_ok());
    }
    updated.store(true, Ordering::SeqCst);
    {
        let spool = driver.spool.lock().unwrap();
        spool
            .connection()
            .execute(
                "UPDATE capture_destinations SET next_retry_at_ms = ?1 WHERE capture_id = ?2",
                rusqlite::params![before - 1, id],
            )
            .unwrap();
    }
    driver
        .deliver(&AtomicBool::new(false), &mut RetryAttempts::new())
        .unwrap();
    let spool = driver.spool.lock().unwrap();
    let destination = spool.capture_destinations(10).unwrap().remove(0);
    assert_eq!(destination.state, "accepted");
    assert_eq!(destination.note_id, Some(66));
    assert_eq!(destination.task_id, None);
    drop(spool);
    let requests = server.finish();
    assert_eq!(requests.len(), 6);
    assert!(
        requests
            .iter()
            .all(|request| !request.path.ends_with("/captures")
                || request.method != "POST"
                || request.body.len() > 10)
    );
}

#[test]
fn frozen_client_name_requires_capability_and_resumes_unchanged_after_upgrade() {
    let updated = Arc::new(AtomicBool::new(false));
    let flag = Arc::clone(&updated);
    let server = Server::start(6, move |r| {
        if r.path.ends_with("/wp/v2/users/me") {
            return reply(200, serde_json::json!({"id": 7}));
        }
        if r.path.ends_with("/capture-capabilities") {
            let mut capabilities = caps_with_capture_features(7);
            if !flag.load(Ordering::SeqCst) {
                capabilities["capture_client_names"] = serde_json::json!(false);
            }
            return reply(200, capabilities);
        }
        if r.method == "GET" {
            return reply(404, serde_json::json!({"code": "not_found"}));
        }
        let manifest: Manifest = serde_json::from_slice(&r.body).unwrap();
        assert_eq!(manifest.client_name.as_deref(), Some("Synthetic laptop"));
        reply(
            200,
            serde_json::json!({
                "protocol_version":1,
                "capture_id":manifest.capture_id,
                "request_digest":format!("{:x}",Sha256::digest(&r.body)),
                "state":"committed","note_id":68,"note_version":1,
                "missing_chunks":[],"replayed":false
            }),
        )
    });
    let (_dir, driver, profile) = setup(&server.root);
    driver
        .spool
        .lock()
        .unwrap()
        .set_client_name(Some("Synthetic laptop".into()))
        .unwrap();
    let id = driver
        .spool
        .lock()
        .unwrap()
        .save_text_capture("Synthetic frozen named capture")
        .unwrap()
        .capture_id;
    let pending = {
        let spool = driver.spool.lock().unwrap();
        PendingCaptureDelivery {
            destination: spool.destination_for_capture(&id).unwrap(),
            profile: profile.clone(),
            capture: spool.get_capture(&id).unwrap(),
            manifest: None,
            parent_capture_id: None,
            parent_receipt: None,
        }
    };
    let bytes = serde_json::to_vec(&driver.build_manifest(&pending).unwrap()).unwrap();
    let digest = driver
        .spool
        .lock()
        .unwrap()
        .freeze_capture_request(&id, &profile.profile_id, &bytes)
        .unwrap();
    driver
        .deliver(&AtomicBool::new(false), &mut RetryAttempts::new())
        .unwrap();
    {
        let spool = driver.spool.lock().unwrap();
        let destination = spool.destination_for_capture(&id).unwrap();
        assert_eq!(destination.state, "queued");
        assert_eq!(destination.error_code.as_deref(), Some("upgrade_required"));
        assert_eq!(destination.request_digest.as_deref(), Some(digest.as_str()));
        assert!(destination.next_retry_at_ms.is_some());
    }
    updated.store(true, Ordering::SeqCst);
    driver
        .spool
        .lock()
        .unwrap()
        .retry_capture_delivery()
        .unwrap();
    driver
        .deliver(&AtomicBool::new(false), &mut RetryAttempts::new())
        .unwrap();
    let spool = driver.spool.lock().unwrap();
    let destination = spool.destination_for_capture(&id).unwrap();
    assert_eq!(destination.state, "accepted");
    assert_eq!(destination.note_id, Some(68));
    assert_eq!(destination.request_digest.as_deref(), Some(digest.as_str()));
    drop(spool);
    let requests = server.finish();
    assert_eq!(requests.len(), 6);
    let posts: Vec<_> = requests
        .iter()
        .filter(|request| request.method == "POST")
        .collect();
    assert_eq!(posts.len(), 1);
    assert_eq!(posts[0].body, bytes);
}

#[test]
fn task_kind_capability_checks_the_made_kind_and_client_name_is_omitted_not_blocking() {
    for (fixture, kinds) in [
        (
            include_str!("../../contracts/text-task-v1.json"),
            serde_json::json!(["selection", "screenshot"]),
        ),
        (
            include_str!("../../contracts/screenshot-task-v1.json"),
            serde_json::json!(["text", "selection"]),
        ),
    ] {
        let server = Server::start(2, move |r| {
            if r.path.ends_with("/wp/v2/users/me") {
                return reply(200, serde_json::json!({"id": 7}));
            }
            let mut capabilities = caps_with_capture_features(7);
            capabilities["capture_task_kinds"] = kinds.clone();
            reply(200, capabilities)
        });
        let (_dir, driver, _) = setup(&server.root);
        let profile = driver
            .spool
            .lock()
            .unwrap()
            .connection_profiles()
            .unwrap()
            .remove(0);
        let mut pending = text_pending(fixture);
        pending.profile = profile.clone();
        pending.destination.profile_id = Some(profile.profile_id);
        let error = driver
            .deliver_pending(&pending, &AtomicBool::new(false))
            .unwrap_err();
        assert_eq!(error.code(), "upgrade_required");
        server.finish();
    }

    let server = Server::start(4, |r| {
        if r.path.ends_with("/wp/v2/users/me") {
            return reply(200, serde_json::json!({"id": 7}));
        }
        if r.path.ends_with("/capture-capabilities") {
            let mut capabilities = caps_with_capture_features(7);
            capabilities["capture_client_names"] = serde_json::json!(false);
            return reply(200, capabilities);
        }
        if r.method == "GET" {
            return reply(404, serde_json::json!({"code": "not_found"}));
        }
        let manifest: Manifest = serde_json::from_slice(&r.body).unwrap();
        assert_eq!(manifest.title.as_deref(), Some("Synthetic title"));
        assert_eq!(manifest.client_name, None);
        assert!(!String::from_utf8_lossy(&r.body).contains("client_name"));
        reply(
            200,
            serde_json::json!({
                "protocol_version":1,
                "capture_id":manifest.capture_id,
                "request_digest":format!("{:x}",Sha256::digest(&r.body)),
                "state":"committed","note_id":67,"note_version":1,
                "missing_chunks":[],"replayed":false
            }),
        )
    });
    let (_dir, driver, _) = setup(&server.root);
    driver
        .spool
        .lock()
        .unwrap()
        .set_client_name(Some("Synthetic laptop".into()))
        .unwrap();
    let id = save_ordinary_capture(
        &driver,
        "Synthetic titled note",
        Some("Synthetic title"),
        None,
    );
    driver
        .deliver(&AtomicBool::new(false), &mut RetryAttempts::new())
        .unwrap();
    let spool = driver.spool.lock().unwrap();
    assert_eq!(
        spool.destination_for_capture(&id).unwrap().state,
        "accepted"
    );
    drop(spool);
    server.finish();
}

#[test]
fn lost_task_response_replays_the_same_bytes_and_ends_with_one_task() {
    let first_body = Arc::new(Mutex::new(None::<Vec<u8>>));
    let recorded = Arc::clone(&first_body);
    let server = Server::start(8, move |r| {
        if r.path.ends_with("/wp/v2/users/me") {
            return reply(200, serde_json::json!({"id": 7}));
        }
        if r.path.ends_with("/capture-capabilities") {
            return reply(200, caps_with_capture_features(7));
        }
        if r.method == "GET" {
            return reply(404, serde_json::json!({"code": "not_found"}));
        }
        let manifest: Manifest = serde_json::from_slice(&r.body).unwrap();
        let receipt = reply(
            200,
            serde_json::json!({
                "protocol_version":1,
                "capture_id":manifest.capture_id,
                "request_digest":format!("{:x}",Sha256::digest(&r.body)),
                "state":"committed","note_id":null,"note_version":null,
                "task_id":77,"missing_chunks":[],"replayed":false
            }),
        );
        let mut slot = recorded.lock().unwrap();
        if slot.is_none() {
            *slot = Some(r.body.clone());
            Reply {
                drop_response: true,
                ..receipt
            }
        } else {
            assert_eq!(slot.as_deref(), Some(r.body.as_slice()));
            receipt
        }
    });
    let (_dir, driver, _) = setup(&server.root);
    let id = save_ordinary_capture(
        &driver,
        "Synthetic text task",
        Some("Synthetic title"),
        Some(CaptureDestinationKind::Task),
    );
    driver
        .deliver(&AtomicBool::new(false), &mut RetryAttempts::new())
        .unwrap();
    {
        let mut spool = driver.spool.lock().unwrap();
        let destination = spool.destination_for_capture(&id).unwrap();
        assert_eq!(destination.state, "queued");
        assert_eq!(
            destination.error_code.as_deref(),
            Some("network_unavailable")
        );
        assert!(destination.task_id.is_none());
        assert!(spool.get_capture(&id).is_ok());
        spool.retry_capture_delivery().unwrap();
    }
    driver
        .deliver(&AtomicBool::new(false), &mut RetryAttempts::new())
        .unwrap();
    let spool = driver.spool.lock().unwrap();
    let destination = spool.destination_for_capture(&id).unwrap();
    assert_eq!(destination.state, "accepted");
    assert_eq!(destination.task_id, Some(77));
    assert_eq!(destination.note_id, None);
    assert_eq!(destination.note_version, None);
    assert_eq!(
        spool
            .list_capture_receipts(10)
            .unwrap()
            .iter()
            .filter(|receipt| receipt.capture_id == id)
            .count(),
        1
    );
    drop(spool);
    let requests = server.finish();
    assert_eq!(
        requests
            .iter()
            .filter(|request| request.method == "POST" && request.path.ends_with("/captures"))
            .count(),
        2
    );
}

#[test]
fn accepted_task_link_uses_tasks_route_and_checks_the_address() {
    let https_root = Url::parse("https://example.invalid/sub/wp-json/pandatask/v1/").unwrap();
    for (object, response) in [
        (
            "task",
            serde_json::json!({"task":{"frontend_url":"https://example.invalid/accepted-task"}}),
        ),
        (
            "note",
            serde_json::json!({"note":{"frontend_url":"https://example.invalid/accepted-note"}}),
        ),
    ] {
        let link = verified_item_link(&https_root, &response, object).unwrap();
        assert_eq!(
            link.as_str(),
            if object == "task" {
                "https://example.invalid/accepted-task"
            } else {
                "https://example.invalid/accepted-note"
            }
        );
    }
    assert!(matches!(
        verified_item_link(
            &https_root,
            &serde_json::json!({"note":{"frontend_url":"https://example.invalid/wrong-shape"}}),
            "task"
        ),
        Err(error) if error.code() == "note_link_unavailable"
    ));

    let server = Server::start(3, |r| {
        if r.path.ends_with("/wp/v2/users/me") {
            return reply(200, serde_json::json!({"id": 7}));
        }
        if r.path.ends_with("/capture-capabilities") {
            return reply(200, caps(7));
        }
        assert_eq!(r.method, "GET");
        assert_eq!(r.path, "/sub/wp-json/pandatask/v1/tasks/77");
        reply(
            200,
            serde_json::json!({"task":{"frontend_url":"https://example.invalid/accepted-task"}}),
        )
    });
    let (_dir, driver, profile) = setup(&server.root);
    let id = save_ordinary_capture(
        &driver,
        "Synthetic accepted task",
        Some("Synthetic title"),
        Some(CaptureDestinationKind::Task),
    );
    {
        let mut spool = driver.spool.lock().unwrap();
        let pending = spool.claim_capture_delivery().unwrap().unwrap();
        assert_eq!(pending.capture.receipt.capture_id, id);
        let bytes = serde_json::to_vec(&driver.build_manifest(&pending).unwrap()).unwrap();
        let digest = spool
            .freeze_capture_request(&id, &profile.profile_id, &bytes)
            .unwrap();
        spool
            .complete_capture_delivery_with_task(
                &id,
                &profile.profile_id,
                &digest,
                None,
                None,
                Some(77),
            )
            .unwrap();
        assert_eq!(
            spool.destination_for_capture(&id).unwrap().task_id,
            Some(77)
        );
    }
    // The synthetic loopback server is HTTP, so the strict same-origin HTTPS
    // link check refuses the returned address after the task route was read.
    assert_eq!(
        driver.accepted_note_url(&id).unwrap_err().code(),
        "note_link_unavailable"
    );
    let requests = server.finish();
    assert_eq!(requests.len(), 3);
    assert_eq!(requests[2].path, "/sub/wp-json/pandatask/v1/tasks/77");
}

#[test]
fn screenshot_task_with_note_and_task_opens_the_note_first() {
    let server = Server::start(3, |r| {
        if r.path.ends_with("/wp/v2/users/me") {
            return reply(200, serde_json::json!({"id": 7}));
        }
        if r.path.ends_with("/capture-capabilities") {
            return reply(200, caps(7));
        }
        assert!(r.path.contains("/notes/55?"));
        assert!(!r.path.contains("/tasks/"));
        reply(200, serde_json::json!({"note":{"frontend_url":null}}))
    });
    let (_dir, driver, profile) = setup(&server.root);
    let id = save_ordinary_capture(
        &driver,
        "Synthetic screenshot task",
        Some("Synthetic title"),
        Some(CaptureDestinationKind::Task),
    );
    {
        let mut spool = driver.spool.lock().unwrap();
        let pending = spool.claim_capture_delivery().unwrap().unwrap();
        let bytes = serde_json::to_vec(&driver.build_manifest(&pending).unwrap()).unwrap();
        let digest = spool
            .freeze_capture_request(&id, &profile.profile_id, &bytes)
            .unwrap();
        spool
            .complete_capture_delivery_with_task(
                &id,
                &profile.profile_id,
                &digest,
                Some(55),
                Some(2),
                Some(88),
            )
            .unwrap();
    }
    assert_eq!(
        driver.accepted_note_url(&id).unwrap_err().code(),
        "note_link_unavailable"
    );
    server.finish();
}

#[test]
fn accepted_screenshot_task_falls_back_to_task_when_the_note_is_gone() {
    let server = Server::start(4, |r| {
        if r.path.ends_with("/wp/v2/users/me") {
            return reply(200, serde_json::json!({"id": 7}));
        }
        if r.path.ends_with("/capture-capabilities") {
            return reply(200, caps(7));
        }
        if r.path.contains("/notes/55?") {
            return reply(404, serde_json::json!({"code": "not_found"}));
        }
        assert_eq!(r.path, "/sub/wp-json/pandatask/v1/tasks/88");
        reply(
            200,
            serde_json::json!({"task":{"frontend_url":"https://example.invalid/accepted-task"}}),
        )
    });
    let (_dir, driver, profile) = setup(&server.root);
    let id = save_ordinary_capture(
        &driver,
        "Synthetic screenshot task",
        Some("Synthetic title"),
        Some(CaptureDestinationKind::Task),
    );
    {
        let mut spool = driver.spool.lock().unwrap();
        let pending = spool.claim_capture_delivery().unwrap().unwrap();
        let bytes = serde_json::to_vec(&driver.build_manifest(&pending).unwrap()).unwrap();
        let digest = spool
            .freeze_capture_request(&id, &profile.profile_id, &bytes)
            .unwrap();
        spool
            .complete_capture_delivery_with_task(
                &id,
                &profile.profile_id,
                &digest,
                Some(55),
                Some(2),
                Some(88),
            )
            .unwrap();
    }
    assert_eq!(
        driver.accepted_note_url(&id).unwrap_err().code(),
        "note_link_unavailable"
    );
    let requests = server.finish();
    assert_eq!(requests.len(), 4);
    assert!(requests[2].path.contains("/notes/55?"));
    assert_eq!(requests[3].path, "/sub/wp-json/pandatask/v1/tasks/88");
}

#[test]
fn markdown_manifest_follows_capability_and_is_omitted_not_blocking() {
    for supports in [false, true] {
        let server = Server::start(4, move |r| {
            if r.path.ends_with("/wp/v2/users/me") {
                return reply(200, serde_json::json!({"id": 7}));
            }
            if r.path.ends_with("/capture-capabilities") {
                let mut capabilities = caps_with_capture_features(7);
                if supports {
                    capabilities["capture_markdown"] = serde_json::json!(true);
                } else {
                    capabilities
                        .as_object_mut()
                        .unwrap()
                        .remove("capture_markdown");
                }
                return reply(200, capabilities);
            }
            if r.method == "GET" {
                return reply(404, serde_json::json!({"code": "not_found"}));
            }
            let manifest: Manifest = serde_json::from_slice(&r.body).unwrap();
            assert_eq!(manifest.text, "**Order** the chairs");
            assert_eq!(
                manifest.content_format,
                supports.then_some(CaptureContentFormat::Markdown)
            );
            assert_eq!(
                String::from_utf8_lossy(&r.body).contains("\"content_format\":\"markdown\""),
                supports
            );
            receipt(
                &manifest.capture_id,
                &format!("{:x}", Sha256::digest(&r.body)),
                "committed",
                serde_json::json!([]),
            )
        });
        let (_dir, driver, _) = setup(&server.root);
        let id = save_markdown_capture(&driver, "**Order** the chairs");
        driver
            .deliver(&AtomicBool::new(false), &mut RetryAttempts::new())
            .unwrap();
        let spool = driver.spool.lock().unwrap();
        let destination = spool.destination_for_capture(&id).unwrap();
        assert_eq!(destination.state, "accepted");
        assert_eq!(destination.error_code, None);
        drop(spool);
        let requests = server.finish();
        assert_eq!(
            requests
                .iter()
                .filter(|request| request.method == "POST")
                .count(),
            1
        );
    }
}

#[test]
fn frozen_markdown_request_requires_capability_and_resumes_unchanged_after_upgrade() {
    let updated = Arc::new(AtomicBool::new(false));
    let flag = Arc::clone(&updated);
    let server = Server::start(6, move |r| {
        if r.path.ends_with("/wp/v2/users/me") {
            return reply(200, serde_json::json!({"id": 7}));
        }
        if r.path.ends_with("/capture-capabilities") {
            let mut capabilities = caps_with_capture_features(7);
            if !flag.load(Ordering::SeqCst) {
                capabilities["capture_markdown"] = serde_json::json!(false);
            }
            return reply(200, capabilities);
        }
        if r.method == "GET" {
            return reply(404, serde_json::json!({"code": "not_found"}));
        }
        let manifest: Manifest = serde_json::from_slice(&r.body).unwrap();
        assert_eq!(
            manifest.content_format,
            Some(CaptureContentFormat::Markdown)
        );
        receipt(
            &manifest.capture_id,
            &format!("{:x}", Sha256::digest(&r.body)),
            "committed",
            serde_json::json!([]),
        )
    });
    let (_dir, driver, profile) = setup(&server.root);
    let id = save_markdown_capture(&driver, "**Order** the chairs");
    let pending = {
        let spool = driver.spool.lock().unwrap();
        PendingCaptureDelivery {
            destination: spool.destination_for_capture(&id).unwrap(),
            profile: profile.clone(),
            capture: spool.get_capture(&id).unwrap(),
            manifest: None,
            parent_capture_id: None,
            parent_receipt: None,
        }
    };
    let bytes = serde_json::to_vec(&driver.build_manifest(&pending).unwrap()).unwrap();
    let digest = driver
        .spool
        .lock()
        .unwrap()
        .freeze_capture_request(&id, &profile.profile_id, &bytes)
        .unwrap();
    driver
        .deliver(&AtomicBool::new(false), &mut RetryAttempts::new())
        .unwrap();
    {
        let spool = driver.spool.lock().unwrap();
        let destination = spool.destination_for_capture(&id).unwrap();
        assert_eq!(destination.state, "queued");
        assert_eq!(destination.error_code.as_deref(), Some("upgrade_required"));
        assert_eq!(destination.request_digest.as_deref(), Some(digest.as_str()));
    }
    updated.store(true, Ordering::SeqCst);
    driver
        .spool
        .lock()
        .unwrap()
        .retry_capture_delivery()
        .unwrap();
    driver
        .deliver(&AtomicBool::new(false), &mut RetryAttempts::new())
        .unwrap();
    let spool = driver.spool.lock().unwrap();
    let destination = spool.destination_for_capture(&id).unwrap();
    assert_eq!(destination.state, "accepted");
    assert_eq!(destination.request_digest.as_deref(), Some(digest.as_str()));
    drop(spool);
    let requests = server.finish();
    assert_eq!(requests.len(), 6);
    let posts: Vec<_> = requests
        .iter()
        .filter(|request| request.method == "POST")
        .collect();
    assert_eq!(posts.len(), 1);
    assert_eq!(posts[0].body, bytes);
}
