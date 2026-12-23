//! A bounded, capture-owned media protocol. No filesystem path crosses the UI.
use crate::{key_store::KeyProvider, spool::Spool};
use std::io::{Read, copy};
use tauri::http::{Method, Request, Response, StatusCode, header};

const MAX_BODY: u64 = 8 * 1024 * 1024;
const MAX_IMAGE: u64 = 5 * 1024 * 1024;

pub(crate) fn refused(status: StatusCode) -> Response<Vec<u8>> {
    Response::builder()
        .status(status)
        .header(header::CACHE_CONTROL, "no-store")
        .body(Vec::new())
        .expect("fixed response")
}

pub(crate) fn respond<K: KeyProvider>(
    spool: &std::sync::Mutex<Spool<K>>,
    request: Request<Vec<u8>>,
) -> Response<Vec<u8>> {
    let failure = refused;
    if request.method() != Method::GET && request.method() != Method::HEAD {
        return failure(StatusCode::METHOD_NOT_ALLOWED);
    }
    if request.uri().host() != Some("localhost") || request.uri().query().is_some() {
        return failure(StatusCode::NOT_FOUND);
    }
    let segments: Vec<_> = request
        .uri()
        .path()
        .split('/')
        .filter(|s| !s.is_empty())
        .collect();
    if segments.len() != 2 {
        return failure(StatusCode::NOT_FOUND);
    }
    let media = spool
        .lock()
        .ok()
        .and_then(|spool| spool.local_capture_media(segments[0], segments[1]).ok());
    let Some(mut media) = media else {
        return failure(StatusCode::NOT_FOUND);
    };
    let size = media.descriptor.expected_size;
    if media.descriptor.media_type != "audio/wav" && size > MAX_IMAGE {
        return failure(StatusCode::PAYLOAD_TOO_LARGE);
    }
    let range = request
        .headers()
        .get(header::RANGE)
        .map(|value| value.to_str());
    let selected = match range {
        Some(Ok(value)) => select_range(value, size),
        Some(Err(_)) => None,
        None if size > 0 => Some((0, size.min(MAX_BODY) - 1)),
        None => None,
    };
    let Some((start, end)) = selected else {
        return Response::builder()
            .status(StatusCode::RANGE_NOT_SATISFIABLE)
            .header(header::CONTENT_RANGE, format!("bytes */{size}"))
            .header(header::CACHE_CONTROL, "no-store")
            .body(Vec::new())
            .expect("fixed response");
    };
    let length = end - start + 1;
    let partial = range.is_some() || length != size;
    let mut response = Response::builder()
        .status(if partial {
            StatusCode::PARTIAL_CONTENT
        } else {
            StatusCode::OK
        })
        .header(header::CONTENT_TYPE, &media.descriptor.media_type)
        .header(header::CACHE_CONTROL, "no-store")
        .header(header::ACCEPT_RANGES, "bytes")
        .header("X-Content-Type-Options", "nosniff")
        .header(header::CONTENT_LENGTH, length);
    if partial {
        response = response.header(header::CONTENT_RANGE, format!("bytes {start}-{end}/{size}"));
    }
    let mut bytes = Vec::new();
    if request.method() != Method::HEAD {
        // Authenticate each discarded chunk too. Memory remains bounded even
        // when a browser seeks near the end of a recording.
        if copy(&mut media.reader.by_ref().take(start), &mut std::io::sink()).ok() != Some(start) {
            return failure(StatusCode::NOT_FOUND);
        }
        if media
            .reader
            .by_ref()
            .take(length)
            .read_to_end(&mut bytes)
            .ok()
            .map(|n| n as u64)
            != Some(length)
        {
            return failure(StatusCode::NOT_FOUND);
        }
    }
    response.body(bytes).expect("fixed response")
}

fn select_range(value: &str, size: u64) -> Option<(u64, u64)> {
    let (start, end) = value.strip_prefix("bytes=")?.split_once('-')?;
    if size == 0 || value.contains(',') {
        return None;
    }
    let parse = |v: &str| {
        if !v.is_empty() && v.bytes().all(|c| c.is_ascii_digit()) {
            v.parse::<u64>().ok()
        } else {
            None
        }
    };
    let (start, end) = if start.is_empty() {
        let count = parse(end)?.min(size).min(MAX_BODY);
        if count == 0 {
            return None;
        }
        (size - count, size - 1)
    } else {
        let first = parse(start)?;
        let last = if end.is_empty() {
            size - 1
        } else {
            parse(end)?.min(size - 1)
        };
        if first >= size || last < first {
            return None;
        }
        (first, last.min(first.saturating_add(MAX_BODY - 1)))
    };
    Some((start, end))
}

#[cfg(test)]
mod tests {
    use super::*;
    #[test]
    fn browser_seeking_is_bounded_and_malformed_ranges_are_rejected() {
        assert_eq!(
            select_range("bytes=100-", 100_000_000),
            Some((100, 100 + MAX_BODY - 1))
        );
        assert_eq!(select_range("bytes=-44", 1000), Some((956, 999)));
        assert_eq!(select_range("bytes=999-4000", 1000), Some((999, 999)));
        for value in [
            "bytes=1000-",
            "bytes=3-2",
            "bytes=-0",
            "bytes=1-2,4-5",
            "bytes= 1-2",
            "bytes=+1-2",
            "bytes=0-18446744073709551616",
        ] {
            assert_eq!(select_range(value, 1000), None, "{value}");
        }
    }
}
