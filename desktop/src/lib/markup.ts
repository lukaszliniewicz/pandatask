/** Marks on a screenshot, in the picture's own pixels. */

export interface Point { x: number; y: number }
export type AreaTool = 'arrow' | 'box' | 'highlight' | 'blur';
export type MarkTool = AreaTool | 'text';
export type Mark =
  | { tool: AreaTool; from: Point; to: Point }
  | { tool: 'text'; at: Point; text: string };

type Size = { width: number; height: number };
type Area = Point & Size;
type Pen = CanvasRenderingContext2D;

const INK = '#e02f4b';
const EDGE = 'rgb(255 255 255 / 90%)';
const HIGHLIGHT = 'rgb(255 214 10 / 38%)';
const FONT = 'Inter, system-ui, sans-serif';

const clamp = (value: number, low: number, high: number) => Math.min(Math.max(value, low), high);

/** Lines and letters grow with the picture, so they look alike once it is scaled to fit. */
export function lineWidth({ width, height }: Size): number {
  return clamp(Math.max(width, height) / 300, 2, 10);
}

export function textSize(picture: Size): number {
  return Math.round(lineWidth(picture) * 6);
}

/** Whole pixels inside the picture, whichever way the pointer was dragged. */
export function areaOf(from: Point, to: Point, { width, height }: Size): Area {
  const x = clamp(Math.floor(Math.min(from.x, to.x)), 0, width);
  const y = clamp(Math.floor(Math.min(from.y, to.y)), 0, height);
  return {
    x,
    y,
    width: clamp(Math.ceil(Math.max(from.x, to.x)), 0, width) - x,
    height: clamp(Math.ceil(Math.max(from.y, to.y)), 0, height) - y,
  };
}

/** Where words may start: with room for a few letters, and for their height. */
export function textStart(at: Point, picture: Size): Point {
  return { x: clamp(at.x, 0, picture.width * 0.75), y: clamp(at.y, 0, Math.max(0, picture.height - textSize(picture) * 1.3)) };
}

/** A click that barely moved is not a mark. */
export function isDrawn(tool: AreaTool, from: Point, to: Point, picture: Size): boolean {
  const least = lineWidth(picture) * 2;
  if (tool === 'arrow') return Math.hypot(to.x - from.x, to.y - from.y) >= least * 2;
  const area = areaOf(from, to, picture);
  return area.width >= least && area.height >= least;
}

/** How coarse a blur is. Each block spans more than one letter of the text it
 * covers, so what stays is a wash of colour that cannot be read back. */
export function blurGrid({ width, height }: Size): { columns: number; rows: number } {
  const block = clamp(Math.min(width, height) / 2, 20, 64);
  return { columns: Math.max(1, Math.round(width / block)), rows: Math.max(1, Math.round(height / block)) };
}

/** The mean colour of every block, as pixels of a picture that size. */
export function averageBlocks(pixels: Uint8ClampedArray, { width, height }: Size, columns: number, rows: number): Uint8ClampedArray<ArrayBuffer> {
  const sums = new Float64Array(columns * rows * 4);
  const counts = new Uint32Array(columns * rows);
  for (let y = 0; y < height; y += 1) {
    const row = Math.floor(y * rows / height) * columns;
    for (let x = 0; x < width; x += 1) {
      const block = row + Math.floor(x * columns / width);
      const at = (y * width + x) * 4;
      counts[block]! += 1;
      for (let channel = 0; channel < 4; channel += 1) sums[block * 4 + channel]! += pixels[at + channel]!;
    }
  }
  return new Uint8ClampedArray(sums.map((sum, index) => sum / counts[index >> 2]!));
}

/** The panel size that shows a picture at its own size, with room for the tools.
 * The native side keeps it within the screen. */
export function markupPanelSize({ width, height }: Size, pixelRatio: number): Size {
  const ratio = pixelRatio > 0 ? pixelRatio : 1;
  return { width: Math.max(560, Math.ceil(width / ratio) + 32), height: Math.max(420, Math.ceil(height / ratio) + 150) };
}

function blur(pen: Pen, area: Area) {
  const { columns, rows } = blurGrid(area);
  const small = document.createElement('canvas');
  small.width = columns;
  small.height = rows;
  const smallPen = small.getContext('2d');
  if (!smallPen) throw new Error('No drawing surface.');
  const { data } = pen.getImageData(area.x, area.y, area.width, area.height);
  smallPen.putImageData(new ImageData(averageBlocks(data, area, columns, rows), columns, rows), 0, 0);
  pen.save();
  pen.imageSmoothingEnabled = true;
  pen.imageSmoothingQuality = 'high';
  // Opaque ground first: a soft edge must not let the original through.
  pen.clearRect(area.x, area.y, area.width, area.height);
  pen.drawImage(small, area.x, area.y, area.width, area.height);
  pen.restore();
}

/** Red with a light edge shows on dark and light pictures alike. */
function strokeTwice(pen: Pen, width: number, trace: () => void) {
  pen.lineJoin = 'round';
  pen.lineCap = 'round';
  for (const [style, extra] of [[EDGE, width * 0.9], [INK, 0]] as const) {
    pen.strokeStyle = style;
    pen.lineWidth = width + extra;
    pen.beginPath();
    trace();
    pen.stroke();
  }
}

function arrow(pen: Pen, from: Point, to: Point, width: number) {
  const angle = Math.atan2(to.y - from.y, to.x - from.x);
  const head = Math.min(width * 6, Math.hypot(to.x - from.x, to.y - from.y) / 2);
  strokeTwice(pen, width, () => {
    pen.moveTo(from.x, from.y);
    pen.lineTo(to.x, to.y);
    for (const side of [-1, 1]) {
      pen.moveTo(to.x, to.y);
      pen.lineTo(to.x - head * Math.cos(angle + side * 0.5), to.y - head * Math.sin(angle + side * 0.5));
    }
  });
}

export function drawMark(pen: Pen, mark: Mark, picture: Size) {
  const width = lineWidth(picture);
  pen.save();
  if (mark.tool === 'text') {
    const size = textSize(picture);
    pen.font = `600 ${size}px ${FONT}`;
    pen.textBaseline = 'top';
    pen.lineJoin = 'round';
    pen.lineWidth = size / 4;
    pen.strokeStyle = EDGE;
    pen.fillStyle = INK;
    // Words that would run out of the picture start further to the left.
    const x = Math.max(size / 4, Math.min(mark.at.x, picture.width - pen.measureText(mark.text).width - size / 4));
    pen.strokeText(mark.text, x, mark.at.y);
    pen.fillText(mark.text, x, mark.at.y);
  } else if (mark.tool === 'arrow') {
    arrow(pen, mark.from, mark.to, width);
  } else {
    const area = areaOf(mark.from, mark.to, picture);
    if (mark.tool === 'highlight') {
      pen.fillStyle = HIGHLIGHT;
      pen.fillRect(area.x, area.y, area.width, area.height);
    } else if (mark.tool === 'box') {
      strokeTwice(pen, width, () => pen.rect(area.x, area.y, area.width, area.height));
    }
  }
  pen.restore();
}

/** Blurs go first and on the bare picture: whatever the order of drawing, an
 * arrow or a word stays sharp and never becomes part of a blur. */
export function drawMarked(pen: Pen, image: CanvasImageSource, marks: readonly Mark[], picture: Size) {
  pen.clearRect(0, 0, picture.width, picture.height);
  pen.drawImage(image, 0, 0);
  for (const mark of marks) if (mark.tool === 'blur') blur(pen, areaOf(mark.from, mark.to, picture));
  for (const mark of marks) if (mark.tool !== 'blur') drawMark(pen, mark, picture);
}
