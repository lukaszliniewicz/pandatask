//! One-shot PipeWire frame acquisition for portal-provided screencast nodes.

use std::{
    cell::RefCell, collections::HashSet, io::Cursor, os::fd::OwnedFd, rc::Rc, time::Duration,
};

use pipewire as pw;
use pw::spa::{
    buffer::{
        ChunkFlags, DataFlags, DataType,
        meta::{
            MetaHeader, MetaHeaderFlags, MetaVideoCrop, MetaVideoTransform, MetaVideoTransformValue,
        },
    },
    param::{
        ParamType,
        format::FormatProperties,
        video::{VideoFormat, VideoInfoRaw},
    },
    pod::{ChoiceValue, Pod, Value, serialize::PodSerializer},
    utils::{Choice, ChoiceEnum, ChoiceFlags, Fraction, Rectangle, SpaTypes},
};

use crate::{
    error::{CaptureError, Result},
    region_image::{Frame, MAX_FRAME_BYTES, MAX_MONITORS, PixelFormat, copy_frame},
};

const MAX_DIMENSION: u32 = 16_384;
const CAPTURE_TIMEOUT: Duration = Duration::from_secs(10);

#[derive(Clone, Copy, Debug, Eq, PartialEq)]
pub(crate) struct Source {
    pub node_id: u32,
    pub position: Option<(i32, i32)>,
    pub logical_size: Option<(i32, i32)>,
}

#[derive(Clone, Copy)]
struct FormatInfo {
    width: u32,
    height: u32,
    pixel_format: PixelFormat,
}

struct CaptureState {
    frames: Vec<Option<Frame>>,
    captured: usize,
    total_bytes: usize,
    error: Option<CaptureError>,
    mainloop: pw::main_loop::MainLoopRc,
}

struct StreamUserData {
    index: usize,
    source: Source,
    format: Option<FormatInfo>,
    state: Rc<RefCell<CaptureState>>,
}

fn validate_sources(sources: &[Source]) -> Result<()> {
    if sources.is_empty() || sources.len() > MAX_MONITORS {
        return Err(CaptureError::ScreenshotUnavailable);
    }

    let mut node_ids = HashSet::with_capacity(sources.len());
    if sources.iter().any(|source| {
        source.node_id == 0 || source.node_id == u32::MAX || !node_ids.insert(source.node_id)
    }) {
        return Err(CaptureError::ScreenshotUnavailable);
    }
    Ok(())
}

fn pixel_format(format: VideoFormat) -> Option<PixelFormat> {
    match format {
        VideoFormat::BGRA => Some(PixelFormat::Bgra),
        VideoFormat::BGRx => Some(PixelFormat::Bgrx),
        VideoFormat::RGBA => Some(PixelFormat::Rgba),
        VideoFormat::RGBx => Some(PixelFormat::Rgbx),
        _ => None,
    }
}

fn serialize_object(object: pw::spa::pod::Object) -> Result<Vec<u8>> {
    PodSerializer::serialize(Cursor::new(Vec::new()), &Value::Object(object))
        .map(|serialized| serialized.0.into_inner())
        .map_err(|_| CaptureError::ScreenshotCaptureFailed)
}

fn enum_format_pod() -> Result<Vec<u8>> {
    let object = pw::spa::pod::object!(
        SpaTypes::ObjectParamFormat,
        ParamType::EnumFormat,
        pw::spa::pod::property!(
            FormatProperties::MediaType,
            Id,
            pw::spa::param::format::MediaType::Video
        ),
        pw::spa::pod::property!(
            FormatProperties::MediaSubtype,
            Id,
            pw::spa::param::format::MediaSubtype::Raw
        ),
        pw::spa::pod::property!(
            FormatProperties::VideoFormat,
            Choice,
            Enum,
            Id,
            VideoFormat::BGRA,
            VideoFormat::BGRA,
            VideoFormat::BGRx,
            VideoFormat::RGBA,
            VideoFormat::RGBx,
        ),
        pw::spa::pod::property!(
            FormatProperties::VideoSize,
            Choice,
            Range,
            Rectangle,
            Rectangle {
                width: 1_920,
                height: 1_080
            },
            Rectangle {
                width: 1,
                height: 1
            },
            Rectangle {
                width: MAX_DIMENSION,
                height: MAX_DIMENSION
            }
        ),
        pw::spa::pod::property!(
            FormatProperties::VideoFramerate,
            Choice,
            Range,
            Fraction,
            Fraction { num: 30, denom: 1 },
            Fraction { num: 0, denom: 1 },
            Fraction {
                num: 1_000,
                denom: 1
            }
        ),
    );
    serialize_object(object)
}

fn memory_type_mask() -> i32 {
    ((1_u32 << DataType::MemPtr.as_raw()) | (1_u32 << DataType::MemFd.as_raw())) as i32
}

fn buffers_pod() -> Result<Vec<u8>> {
    let mask = memory_type_mask();
    let data_types = Value::Choice(ChoiceValue::Int(Choice(
        ChoiceFlags::empty(),
        ChoiceEnum::Flags {
            default: mask,
            flags: Vec::new(),
        },
    )));
    let object = pw::spa::pod::Object {
        type_: SpaTypes::ObjectParamBuffers.as_raw(),
        id: ParamType::Buffers.as_raw(),
        properties: vec![pw::spa::pod::Property {
            key: pw::spa::sys::SPA_PARAM_BUFFERS_dataType,
            flags: pw::spa::pod::PropertyFlags::empty(),
            value: data_types,
        }],
    };
    serialize_object(object)
}

fn set_failure(state: &Rc<RefCell<CaptureState>>, error: CaptureError) {
    let mut state = state.borrow_mut();
    if state.error.is_none() {
        state.error = Some(error);
    }
    state.mainloop.quit();
}

fn parse_format_pod(param: &Pod) -> Result<FormatInfo> {
    let (media_type, media_subtype) = pw::spa::param::format_utils::parse_format(param)
        .map_err(|_| CaptureError::ScreenshotCaptureFailed)?;
    if media_type != pw::spa::param::format::MediaType::Video
        || media_subtype != pw::spa::param::format::MediaSubtype::Raw
    {
        return Err(CaptureError::ScreenshotCaptureFailed);
    }

    let mut info = VideoInfoRaw::default();
    info.parse(param)
        .map_err(|_| CaptureError::ScreenshotCaptureFailed)?;
    let dimensions = info.size();
    let format = pixel_format(info.format()).ok_or(CaptureError::ScreenshotCaptureFailed)?;
    let pixel_bytes = u64::from(dimensions.width)
        .checked_mul(u64::from(dimensions.height))
        .and_then(|pixels| pixels.checked_mul(4))
        .ok_or(CaptureError::ScreenshotCaptureFailed)?;
    if dimensions.width == 0
        || dimensions.height == 0
        || dimensions.width > MAX_DIMENSION
        || dimensions.height > MAX_DIMENSION
        || pixel_bytes > MAX_FRAME_BYTES as u64
    {
        return Err(CaptureError::ScreenshotCaptureFailed);
    }

    Ok(FormatInfo {
        width: dimensions.width,
        height: dimensions.height,
        pixel_format: format,
    })
}

fn copy_buffer(stream: &pw::stream::Stream, user_data: &StreamUserData) -> Result<Option<Frame>> {
    let Some(mut buffer) = stream.dequeue_buffer() else {
        return Ok(None);
    };
    if buffer.find_meta::<MetaHeader>().is_some_and(|header| {
        header.flags().intersects(
            MetaHeaderFlags::CORRUPTED | MetaHeaderFlags::GAP | MetaHeaderFlags::DELTA_UNIT,
        )
    }) {
        return Err(CaptureError::ScreenshotCaptureFailed);
    }
    if buffer
        .find_meta::<MetaVideoTransform>()
        .is_some_and(|meta| meta.transform() != MetaVideoTransformValue::NONE)
    {
        return Err(CaptureError::ScreenshotCaptureFailed);
    }
    if let Some(crop) = buffer.find_meta::<MetaVideoCrop>() {
        let crop = crop.meta_region();
        if crop.is_valid()
            && user_data.format.is_none_or(|format| {
                crop.position().x != 0
                    || crop.position().y != 0
                    || crop.size().width != format.width
                    || crop.size().height != format.height
            })
        {
            return Err(CaptureError::ScreenshotCaptureFailed);
        }
    }
    let planes = buffer.datas_mut();
    if planes.len() != 1 {
        return Err(CaptureError::ScreenshotCaptureFailed);
    }
    let data = &mut planes[0];
    let data_type = data.type_();
    if data_type != DataType::MemPtr && data_type != DataType::MemFd {
        return Err(CaptureError::ScreenshotCaptureFailed);
    }
    if !data.flags().contains(DataFlags::READABLE) {
        return Err(CaptureError::ScreenshotCaptureFailed);
    }

    let maxsize = usize::try_from(data.as_raw().maxsize)
        .map_err(|_| CaptureError::ScreenshotCaptureFailed)?;
    if maxsize == 0 || data.as_raw().chunk.is_null() {
        return Err(CaptureError::ScreenshotCaptureFailed);
    }
    let chunk = data.chunk();
    if chunk.flags().contains(ChunkFlags::CORRUPTED) {
        return Err(CaptureError::ScreenshotCaptureFailed);
    }

    let chunk_size = (chunk.size() as usize).min(maxsize);
    if chunk_size == 0 {
        return Ok(None);
    }
    let offset = (chunk.offset() as usize) % maxsize;
    let stride = chunk.stride();
    let format = user_data
        .format
        .ok_or(CaptureError::ScreenshotCaptureFailed)?;
    let frame_bytes = (u64::from(format.width) * u64::from(format.height) * 4) as usize;
    if user_data
        .state
        .borrow()
        .total_bytes
        .checked_add(frame_bytes)
        .is_none_or(|n| n > MAX_FRAME_BYTES)
    {
        return Err(CaptureError::ScreenshotCaptureFailed);
    }
    let backing = data.data().ok_or(CaptureError::ScreenshotCaptureFailed)?;
    let backing = backing
        .get(..maxsize)
        .ok_or(CaptureError::ScreenshotCaptureFailed)?;
    let mut frame = copy_frame(
        backing,
        format.width,
        format.height,
        offset,
        stride,
        chunk_size,
        format.pixel_format,
    )?;
    frame.position = user_data.source.position;
    frame.logical_size = user_data.source.logical_size;
    Ok(Some(frame))
}

/// Captures one packed CPU-readable frame from every supplied portal node.
///
/// This function is synchronous by design: PipeWire's local objects are created,
/// serviced, and destroyed on the calling thread. Callers should run it on a
/// blocking worker.
pub(crate) fn snapshot(fd: OwnedFd, sources: Vec<Source>) -> Result<Vec<Frame>> {
    validate_sources(&sources)?;

    pw::init();
    let mainloop =
        pw::main_loop::MainLoopRc::new(None).map_err(|_| CaptureError::ScreenshotUnavailable)?;
    let context = pw::context::ContextRc::new(&mainloop, None)
        .map_err(|_| CaptureError::ScreenshotUnavailable)?;
    let core = context
        .connect_fd_rc(fd, None)
        .map_err(|_| CaptureError::ScreenshotUnavailable)?;
    let state = Rc::new(RefCell::new(CaptureState {
        frames: std::iter::repeat_with(|| None)
            .take(sources.len())
            .collect(),
        captured: 0,
        total_bytes: 0,
        error: None,
        mainloop: mainloop.clone(),
    }));
    let core_state = state.clone();
    let core_listener = core
        .add_listener_local()
        .error(move |_, _, _, _| {
            set_failure(&core_state, CaptureError::ScreenshotUnavailable);
        })
        .register();

    let mut streams = Vec::with_capacity(sources.len());
    for _ in &sources {
        let stream = pw::stream::StreamBox::new(
            &core,
            "pandatask-screencast",
            pw::properties::properties! {
                *pw::keys::MEDIA_TYPE => "Video",
                *pw::keys::MEDIA_CATEGORY => "Capture",
                *pw::keys::MEDIA_ROLE => "Screen",
            },
        )
        .map_err(|_| CaptureError::ScreenshotUnavailable)?;
        streams.push(stream);
    }

    let mut listeners = Vec::with_capacity(streams.len());
    for (index, (stream, source)) in streams.iter().zip(sources.iter().copied()).enumerate() {
        let user_data = StreamUserData {
            index,
            source,
            format: None,
            state: state.clone(),
        };
        let listener = stream
            .add_local_listener_with_user_data(user_data)
            .state_changed(|_, user_data, _, new_state| {
                if matches!(new_state, pw::stream::StreamState::Error(_)) {
                    set_failure(&user_data.state, CaptureError::ScreenshotUnavailable);
                }
            })
            .param_changed(|stream, user_data, id, param| {
                if id != ParamType::Format.as_raw() {
                    return;
                }
                let Some(param) = param else {
                    set_failure(&user_data.state, CaptureError::ScreenshotCaptureFailed);
                    return;
                };
                let format = match parse_format_pod(param) {
                    Ok(format) => format,
                    Err(error) => {
                        set_failure(&user_data.state, error);
                        return;
                    }
                };
                user_data.format = Some(format);
                let params_bytes = match buffers_pod() {
                    Ok(params) => params,
                    Err(error) => {
                        set_failure(&user_data.state, error);
                        return;
                    }
                };
                let mut pod = match Pod::from_bytes(&params_bytes) {
                    Some(pod) => pod,
                    None => {
                        set_failure(&user_data.state, CaptureError::ScreenshotCaptureFailed);
                        return;
                    }
                };
                if stream
                    .update_params(std::slice::from_mut(&mut pod))
                    .is_err()
                {
                    set_failure(&user_data.state, CaptureError::ScreenshotUnavailable);
                }
            })
            .process(|stream, user_data| {
                if state_has_frame(&user_data.state, user_data.index) {
                    let _ = stream.dequeue_buffer();
                    return;
                }
                match copy_buffer(stream, user_data) {
                    Ok(Some(frame)) => {
                        let mut state = user_data.state.borrow_mut();
                        if state.error.is_some() {
                            return;
                        }
                        let Some(total_bytes) = state.total_bytes.checked_add(frame.pixels.len())
                        else {
                            drop(state);
                            set_failure(&user_data.state, CaptureError::ScreenshotCaptureFailed);
                            return;
                        };
                        if total_bytes > MAX_FRAME_BYTES {
                            drop(state);
                            set_failure(&user_data.state, CaptureError::ScreenshotCaptureFailed);
                            return;
                        }
                        state.total_bytes = total_bytes;
                        state.frames[user_data.index] = Some(frame);
                        state.captured += 1;
                        if state.captured == state.frames.len() {
                            state.mainloop.quit();
                        }
                    }
                    Ok(None) => {}
                    Err(error) => set_failure(&user_data.state, error),
                }
            })
            .register()
            .map_err(|_| CaptureError::ScreenshotUnavailable)?;
        listeners.push(listener);
    }

    let format_bytes = enum_format_pod()?;
    for (stream, source) in streams.iter().zip(sources.iter()) {
        let mut param =
            Pod::from_bytes(&format_bytes).ok_or(CaptureError::ScreenshotCaptureFailed)?;
        stream
            .connect(
                pw::spa::utils::Direction::Input,
                Some(source.node_id),
                pw::stream::StreamFlags::AUTOCONNECT | pw::stream::StreamFlags::MAP_BUFFERS,
                std::slice::from_mut(&mut param),
            )
            .map_err(|_| CaptureError::ScreenshotUnavailable)?;
    }

    let timer_state = state.clone();
    let timer = mainloop.loop_().add_timer(move |_| {
        set_failure(&timer_state, CaptureError::ScreenshotUnavailable);
    });
    timer
        .update_timer(Some(CAPTURE_TIMEOUT), None)
        .into_result()
        .map_err(|_| CaptureError::ScreenshotUnavailable)?;

    mainloop.run();
    drop(timer);
    drop(listeners);
    drop(streams);
    drop(core_listener);
    drop(core);
    drop(context);
    drop(mainloop);

    let mut state = Rc::try_unwrap(state)
        .map_err(|_| CaptureError::ScreenshotUnavailable)?
        .into_inner();
    if let Some(error) = state.error.take() {
        return Err(error);
    }
    if state.captured != sources.len() {
        return Err(CaptureError::ScreenshotUnavailable);
    }
    state
        .frames
        .into_iter()
        .map(|frame| frame.ok_or(CaptureError::ScreenshotUnavailable))
        .collect()
}

fn state_has_frame(state: &Rc<RefCell<CaptureState>>, index: usize) -> bool {
    let state = state.borrow();
    state.error.is_some() || state.frames[index].is_some()
}

#[cfg(test)]
mod tests {
    use super::*;

    fn object(bytes: &[u8]) -> pw::spa::pod::Object {
        let (_, value) =
            pw::spa::pod::deserialize::PodDeserializer::deserialize_any_from(bytes).unwrap();
        let Value::Object(object) = value else {
            panic!("SPA object")
        };
        object
    }

    #[test]
    fn enum_format_pod_is_packed_raw_video_with_bounded_dimensions() {
        let bytes = enum_format_pod().expect("format pod serializes");
        let _pod = Pod::from_bytes(&bytes).expect("serialized format pod is valid");

        let object = object(&bytes);
        assert_eq!(object.type_, SpaTypes::ObjectParamFormat.as_raw());
        assert_eq!(object.id, ParamType::EnumFormat.as_raw());
        let format = object
            .properties
            .iter()
            .find(|p| p.key == FormatProperties::VideoFormat.as_raw())
            .unwrap();
        let Value::Choice(ChoiceValue::Id(Choice(
            _,
            ChoiceEnum::Enum {
                default,
                alternatives,
            },
        ))) = &format.value
        else {
            panic!("format enum")
        };
        assert_eq!(default.0, VideoFormat::BGRA.as_raw());
        assert_eq!(
            alternatives.iter().map(|v| v.0).collect::<Vec<_>>(),
            vec![
                VideoFormat::BGRA.as_raw(),
                VideoFormat::BGRx.as_raw(),
                VideoFormat::RGBA.as_raw(),
                VideoFormat::RGBx.as_raw()
            ]
        );
        assert!(
            !object
                .properties
                .iter()
                .any(|p| p.key == FormatProperties::VideoModifier.as_raw())
        );
    }

    #[test]
    fn buffers_pod_requests_only_readable_pointer_or_fd_memory() {
        let bytes = buffers_pod().expect("buffer pod serializes");
        let _pod = Pod::from_bytes(&bytes).expect("serialized buffer pod is valid");
        let object = object(&bytes);
        assert_eq!(object.type_, SpaTypes::ObjectParamBuffers.as_raw());
        assert_eq!(object.id, ParamType::Buffers.as_raw());
        assert_eq!(object.properties.len(), 1);
        assert_eq!(
            object.properties[0].key,
            pw::spa::sys::SPA_PARAM_BUFFERS_dataType
        );
        let Value::Choice(ChoiceValue::Int(Choice(_, ChoiceEnum::Flags { default, flags }))) =
            &object.properties[0].value
        else {
            panic!("flags mask")
        };
        assert!(flags.is_empty());
        assert_eq!(*default, 6);
        assert_eq!(
            memory_type_mask(),
            (1 << DataType::MemPtr.as_raw()) | (1 << DataType::MemFd.as_raw())
        );
        assert_eq!(
            (1 << DataType::DmaBuf.as_raw()) & memory_type_mask() as u32,
            0
        );
    }

    #[test]
    fn source_validation_enforces_count_and_unique_node_ids() {
        assert!(validate_sources(&[]).is_err());
        let too_many: Vec<_> = (0..=MAX_MONITORS as u32)
            .map(|node_id| Source {
                node_id,
                position: None,
                logical_size: None,
            })
            .collect();
        assert!(validate_sources(&too_many).is_err());
        assert!(
            validate_sources(&[
                Source {
                    node_id: 7,
                    position: None,
                    logical_size: None
                },
                Source {
                    node_id: 7,
                    position: Some((1, 2)),
                    logical_size: Some((3, 4))
                },
            ])
            .is_err()
        );
        assert!(
            validate_sources(&[
                Source {
                    node_id: 7,
                    position: Some((-1, 2)),
                    logical_size: Some((1920, 1080))
                },
                Source {
                    node_id: 8,
                    position: None,
                    logical_size: None
                },
            ])
            .is_ok()
        );
    }

    #[test]
    fn only_supported_four_byte_channel_orders_are_accepted() {
        assert!(pixel_format(VideoFormat::BGRA).is_some());
        assert!(pixel_format(VideoFormat::BGRx).is_some());
        assert!(pixel_format(VideoFormat::RGBA).is_some());
        assert!(pixel_format(VideoFormat::RGBx).is_some());
        assert!(pixel_format(VideoFormat::RGB).is_none());
    }
}
