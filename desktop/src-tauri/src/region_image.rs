//! Bounded native frame conversion, selection geometry and anonymous PNG output.

use crate::error::{CaptureError, Result};
use std::{
    fs::File,
    io::{Seek, SeekFrom, Write},
};
use zeroize::Zeroizing;

pub(crate) const MAX_FRAME_BYTES: usize = 256 * 1024 * 1024;
pub(crate) const MAX_MONITORS: usize = 8;
const MAX_DIMENSION: u32 = 16_384;
const MAX_PNG_BYTES: usize = 64 * 1024 * 1024;

#[derive(Clone, Copy)]
pub(crate) enum PixelFormat {
    Bgra,
    Bgrx,
    Rgba,
    Rgbx,
}

pub(crate) struct Frame {
    pub width: u32,
    pub height: u32,
    /// Cairo native-endian opaque ARGB32, tightly packed.
    pub pixels: Zeroizing<Vec<u8>>,
    pub position: Option<(i32, i32)>,
    pub logical_size: Option<(i32, i32)>,
}

pub(crate) fn copy_frame(
    data: &[u8],
    width: u32,
    height: u32,
    offset: usize,
    stride: i32,
    chunk_size: usize,
    format: PixelFormat,
) -> Result<Frame> {
    let fail = || CaptureError::ScreenshotCaptureFailed;
    if width == 0 || height == 0 || width > MAX_DIMENSION || height > MAX_DIMENSION {
        return Err(fail());
    }
    let row = usize::try_from(width)
        .map_err(|_| fail())?
        .checked_mul(4)
        .ok_or_else(fail)?;
    let rows = usize::try_from(height).map_err(|_| fail())?;
    let stride = usize::try_from(stride).map_err(|_| fail())?;
    let length = row
        .checked_mul(rows)
        .filter(|n| *n <= MAX_FRAME_BYTES)
        .ok_or_else(fail)?;
    let span = stride
        .checked_mul(rows - 1)
        .and_then(|n| n.checked_add(row))
        .ok_or_else(fail)?;
    let end = offset.checked_add(span).ok_or_else(fail)?;
    if stride < row || span > chunk_size || end > data.len() {
        return Err(fail());
    }
    let mut pixels = Zeroizing::new(vec![0; length]);
    for y in 0..rows {
        for (src, dst) in data[offset + y * stride..offset + y * stride + row]
            .as_chunks::<4>()
            .0
            .iter()
            .zip(
                pixels[y * row..(y + 1) * row]
                    .as_chunks_mut::<4>()
                    .0
                    .iter_mut(),
            )
        {
            let (r, g, b) = match format {
                PixelFormat::Bgra | PixelFormat::Bgrx => (src[2], src[1], src[0]),
                PixelFormat::Rgba | PixelFormat::Rgbx => (src[0], src[1], src[2]),
            };
            dst.copy_from_slice(&u32::from_be_bytes([255, r, g, b]).to_ne_bytes());
        }
    }
    Ok(Frame {
        width,
        height,
        pixels,
        position: None,
        logical_size: None,
    })
}

#[derive(Clone, Copy, Debug, PartialEq)]
pub(crate) struct Point {
    pub x: f64,
    pub y: f64,
}

#[derive(Clone, Copy, Debug, PartialEq)]
pub(crate) struct Viewport {
    pub x: f64,
    pub y: f64,
    pub width: f64,
    pub height: f64,
}

impl Viewport {
    pub fn fitted(width: f64, height: f64, image_width: u32, image_height: u32) -> Self {
        let scale = (width / f64::from(image_width)).min(height / f64::from(image_height));
        let w = f64::from(image_width) * scale;
        let h = f64::from(image_height) * scale;
        Self {
            x: (width - w) / 2.0,
            y: (height - h) / 2.0,
            width: w,
            height: h,
        }
    }
    pub fn clamp(self, p: Point) -> Point {
        Point {
            x: p.x.clamp(self.x, self.x + self.width),
            y: p.y.clamp(self.y, self.y + self.height),
        }
    }
}

#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub(crate) struct PixelRect {
    pub x: u32,
    pub y: u32,
    pub width: u32,
    pub height: u32,
}

impl PixelRect {
    pub fn from_drag(a: Point, b: Point, view: Viewport, width: u32, height: u32) -> Option<Self> {
        if [a.x, a.y, b.x, b.y, view.x, view.y, view.width, view.height]
            .iter()
            .any(|v| !v.is_finite())
            || view.width <= 0.0
            || view.height <= 0.0
            || width == 0
            || height == 0
        {
            return None;
        }
        let a = view.clamp(a);
        let b = view.clamp(b);
        if (a.x - b.x).abs() < 2.0 || (a.y - b.y).abs() < 2.0 {
            return None;
        }
        let sx = f64::from(width) / view.width;
        let sy = f64::from(height) / view.height;
        let x = ((a.x.min(b.x) - view.x) * sx)
            .floor()
            .clamp(0.0, f64::from(width)) as u32;
        let y = ((a.y.min(b.y) - view.y) * sy)
            .floor()
            .clamp(0.0, f64::from(height)) as u32;
        let right = ((a.x.max(b.x) - view.x) * sx)
            .ceil()
            .clamp(0.0, f64::from(width)) as u32;
        let bottom = ((a.y.max(b.y) - view.y) * sy)
            .ceil()
            .clamp(0.0, f64::from(height)) as u32;
        (right > x && bottom > y).then_some(Self {
            x,
            y,
            width: right - x,
            height: bottom - y,
        })
    }
}

pub(crate) struct CroppedPixels {
    pub width: u32,
    pub height: u32,
    pub rgba: Zeroizing<Vec<u8>>,
}

/// Bounded opaque pixels from a decoded RGB or RGBA image. What was see-through
/// becomes white, as it looks in most places the image could have come from.
pub(crate) fn flatten_pixels(
    pixels: &[u8],
    width: usize,
    height: usize,
    stride: usize,
    channels: usize,
) -> Result<CroppedPixels> {
    let limit = MAX_DIMENSION as usize;
    if width == 0
        || height == 0
        || width > limit
        || height > limit
        || width * height * 4 > MAX_FRAME_BYTES
    {
        return Err(CaptureError::CaptureTooLarge);
    }
    let row = width * channels;
    // The last row of a decoded image may end without its padding.
    if !(3..=4).contains(&channels) || stride < row || pixels.len() < stride * (height - 1) + row {
        return Err(CaptureError::ScreenshotCaptureFailed);
    }
    let mut rgba = Zeroizing::new(Vec::with_capacity(width * height * 4));
    for line in pixels.chunks(stride).take(height) {
        for pixel in line[..row].chunks_exact(channels) {
            let alpha = pixel.get(3).map_or(255, |alpha| u32::from(*alpha));
            for colour in &pixel[..3] {
                let mixed = (u32::from(*colour) * alpha + 255 * (255 - alpha) + 127) / 255;
                rgba.push(mixed as u8);
            }
            rgba.push(255);
        }
    }
    Ok(CroppedPixels {
        width: width as u32,
        height: height as u32,
        rgba,
    })
}

pub(crate) fn crop_argb(
    pixels: &[u8],
    width: u32,
    height: u32,
    rect: PixelRect,
) -> Result<CroppedPixels> {
    let fail = || CaptureError::ScreenshotCaptureFailed;
    if rect.width == 0
        || rect.height == 0
        || rect.x.checked_add(rect.width).is_none_or(|n| n > width)
        || rect.y.checked_add(rect.height).is_none_or(|n| n > height)
    {
        return Err(fail());
    }
    let expected = u64::from(width) * u64::from(height) * 4;
    if expected > MAX_FRAME_BYTES as u64 || pixels.len() as u64 != expected {
        return Err(fail());
    }
    let mut rgba = Zeroizing::new(vec![
        0;
        (u64::from(rect.width) * u64::from(rect.height) * 4)
            as usize
    ]);
    let source_stride = width as usize * 4;
    let target_stride = rect.width as usize * 4;
    for y in 0..rect.height as usize {
        let start = (rect.y as usize + y) * source_stride + rect.x as usize * 4;
        for (source, target) in pixels[start..start + target_stride]
            .as_chunks::<4>()
            .0
            .iter()
            .zip(
                rgba[y * target_stride..(y + 1) * target_stride]
                    .as_chunks_mut::<4>()
                    .0
                    .iter_mut(),
            )
        {
            let [_, r, g, b] = u32::from_ne_bytes(*source).to_be_bytes();
            target.copy_from_slice(&[r, g, b, 255]);
        }
    }
    Ok(CroppedPixels {
        width: rect.width,
        height: rect.height,
        rgba,
    })
}

struct BoundedWriter<'a> {
    file: &'a mut File,
    written: usize,
}
impl Write for BoundedWriter<'_> {
    fn write(&mut self, bytes: &[u8]) -> std::io::Result<usize> {
        if bytes.len() > MAX_PNG_BYTES.saturating_sub(self.written) {
            return Err(std::io::Error::other("screenshot exceeds image budget"));
        }
        let n = self.file.write(bytes)?;
        self.written += n;
        Ok(n)
    }
    fn flush(&mut self) -> std::io::Result<()> {
        self.file.flush()
    }
}

/// Sealed anonymous memory only: no plaintext pathname or temporary directory.
pub(crate) fn encode_png(crop: CroppedPixels) -> Result<File> {
    use rustix::fs::{MemfdFlags, SealFlags, fcntl_add_seals, memfd_create};
    let fail = |_| CaptureError::ScreenshotCaptureFailed;
    let fd = memfd_create(
        c"pandatask-region",
        MemfdFlags::CLOEXEC | MemfdFlags::ALLOW_SEALING,
    )
    .map_err(fail)?;
    let mut file = File::from(fd);
    {
        let mut encoder = png::Encoder::new(
            BoundedWriter {
                file: &mut file,
                written: 0,
            },
            crop.width,
            crop.height,
        );
        encoder.set_color(png::ColorType::Rgba);
        encoder.set_depth(png::BitDepth::Eight);
        let mut writer = encoder
            .write_header()
            .map_err(|_| CaptureError::ScreenshotCaptureFailed)?;
        writer
            .write_image_data(&crop.rgba)
            .map_err(|_| CaptureError::ScreenshotCaptureFailed)?;
        writer
            .finish()
            .map_err(|_| CaptureError::ScreenshotCaptureFailed)?;
    }
    fcntl_add_seals(
        &file,
        SealFlags::WRITE | SealFlags::GROW | SealFlags::SHRINK | SealFlags::SEAL,
    )
    .map_err(fail)?;
    file.seek(SeekFrom::Start(0))
        .map_err(|_| CaptureError::ScreenshotCaptureFailed)?;
    Ok(file)
}

#[cfg(test)]
mod tests {
    use super::*;
    #[test]
    fn converts_formats_padding_offsets_and_discards_alpha() {
        for (format, pixel) in [
            (PixelFormat::Bgra, [30, 20, 10, 0]),
            (PixelFormat::Bgrx, [30, 20, 10, 8]),
            (PixelFormat::Rgba, [10, 20, 30, 0]),
            (PixelFormat::Rgbx, [10, 20, 30, 8]),
        ] {
            let mut bytes = vec![99; 24];
            bytes[4..8].copy_from_slice(&pixel);
            bytes[16..20].copy_from_slice(&pixel);
            let f = copy_frame(&bytes, 1, 2, 4, 12, 16, format).unwrap();
            let crop = crop_argb(
                &f.pixels,
                1,
                2,
                PixelRect {
                    x: 0,
                    y: 0,
                    width: 1,
                    height: 2,
                },
            )
            .unwrap();
            assert_eq!(&*crop.rgba, &[10, 20, 30, 255, 10, 20, 30, 255]);
        }
    }
    #[test]
    fn rejects_invalid_frame_layouts_and_budgets() {
        for (w, h, o, s, n) in [
            (0, 2, 0, 8, 16),
            (2, 2, 0, 7, 16),
            (2, 2, 0, -8, 16),
            (2, 2, 1, 8, 16),
            (2, 2, 0, 8, 15),
            (16_384, 16_384, 0, 65_536, usize::MAX),
        ] {
            assert!(copy_frame(&[0; 16], w, h, o, s, n, PixelFormat::Bgra).is_err());
        }
    }
    #[test]
    fn drag_maps_fractional_scaling_reverse_direction_and_letterboxing() {
        let view = Viewport::fitted(1000., 800., 1500, 900);
        assert_eq!(
            view,
            Viewport {
                x: 0.,
                y: 100.,
                width: 1000.,
                height: 600.
            }
        );
        assert_eq!(
            PixelRect::from_drag(
                Point { x: 800., y: 500. },
                Point { x: 100., y: 200. },
                view,
                1500,
                900
            ),
            Some(PixelRect {
                x: 150,
                y: 150,
                width: 1050,
                height: 450
            })
        );
        assert_eq!(
            PixelRect::from_drag(
                Point { x: -5., y: -5. },
                Point { x: 1005., y: 900. },
                view,
                1500,
                900
            ),
            Some(PixelRect {
                x: 0,
                y: 0,
                width: 1500,
                height: 900
            })
        );
        assert!(
            PixelRect::from_drag(
                Point { x: 10., y: 200. },
                Point { x: 10., y: 205. },
                view,
                1500,
                900
            )
            .is_none()
        );
        assert!(
            PixelRect::from_drag(
                Point {
                    x: f64::NAN,
                    y: 200.
                },
                Point { x: 10., y: 205. },
                view,
                1500,
                900
            )
            .is_none()
        );
    }
    #[test]
    fn flattens_decoded_images_onto_white_and_ignores_row_padding() {
        let see_through = [
            10, 20, 30, 255, 0, 0, 0, 0, 9, 9, 100, 100, 100, 128, 1, 2, 3, 255,
        ];
        let flat = flatten_pixels(&see_through, 2, 2, 10, 4).unwrap();
        assert_eq!(
            flat.rgba.as_slice(),
            [
                10, 20, 30, 255, 255, 255, 255, 255, 177, 177, 177, 255, 1, 2, 3, 255
            ]
        );
        let plain = flatten_pixels(&[1, 2, 3, 0, 4, 5, 6], 1, 2, 4, 3).unwrap();
        assert_eq!(plain.rgba.as_slice(), [1, 2, 3, 255, 4, 5, 6, 255]);
        assert_eq!((plain.width, plain.height), (1, 2));
    }
    #[test]
    fn refuses_decoded_images_that_are_too_large_or_shorter_than_they_claim() {
        assert!(matches!(
            flatten_pixels(&[], 20_000, 1, 80_000, 4),
            Err(CaptureError::CaptureTooLarge)
        ));
        assert!(matches!(
            flatten_pixels(&[], 0, 1, 0, 4),
            Err(CaptureError::CaptureTooLarge)
        ));
        for (pixels, stride, channels) in [(&[0; 7][..], 4, 4), (&[0; 8], 3, 4), (&[0; 8], 4, 2)] {
            assert!(matches!(
                flatten_pixels(pixels, 1, 2, stride, channels),
                Err(CaptureError::ScreenshotCaptureFailed)
            ));
        }
    }
    #[test]
    fn crops_only_selected_pixels_and_png_is_sealed() {
        let data: Vec<u8> = (0..12).flat_map(|i| [i, 2, 3, 0]).collect();
        let f = copy_frame(&data, 4, 3, 0, 16, 48, PixelFormat::Bgra).unwrap();
        let crop = crop_argb(
            &f.pixels,
            4,
            3,
            PixelRect {
                x: 2,
                y: 1,
                width: 2,
                height: 2,
            },
        )
        .unwrap();
        assert_eq!(
            &*crop.rgba,
            &[3, 2, 6, 255, 3, 2, 7, 255, 3, 2, 10, 255, 3, 2, 11, 255]
        );
        let mut file = encode_png(crop).unwrap();
        let decoder = png::Decoder::new(std::io::BufReader::new(file.try_clone().unwrap()));
        let mut reader = decoder.read_info().unwrap();
        let mut output = vec![0; reader.output_buffer_size().unwrap()];
        let info = reader.next_frame(&mut output).unwrap();
        assert_eq!((info.width, info.height), (2, 2));
        assert_eq!(output[2], 6);
        assert!(file.write_all(b"x").is_err());
        assert!(
            crop_argb(
                &f.pixels,
                4,
                3,
                PixelRect {
                    x: 4,
                    y: 0,
                    width: 1,
                    height: 1
                }
            )
            .is_err()
        );
    }
}
