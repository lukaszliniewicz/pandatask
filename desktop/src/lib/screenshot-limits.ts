import type { DecryptedCapture } from './types';

const MAX_BYTES = 5 * 1024 * 1024;
const MAX_EDGE = 8_192;
const MAX_PIXELS = 32_000_000;

/** Whether Pandatask would refuse a PNG of this size. It stays on the device then. */
export function tooLargeToSend(bytes: number, width = 0, height = 0): boolean {
  return bytes > MAX_BYTES || width > MAX_EDGE || height > MAX_EDGE || width * height > MAX_PIXELS;
}

/** Whether a saved screenshot needs a smaller copy before it can be sent. */
export function screenshotNeedsCopy(capture: DecryptedCapture): boolean {
  return capture.attachmentCapture?.kind === 'screenshot' && capture.attachmentCapture.attachments.some((asset) =>
    asset.role === 'screenshot' && asset.mediaType === 'image/png'
      && tooLargeToSend(asset.expectedSize, asset.dimensions?.width, asset.dimensions?.height));
}
