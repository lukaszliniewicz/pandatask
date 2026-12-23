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

type Colour = [number, number, number];

/** One colour for a whole area. This is all a blur keeps of what it covers:
 * blurring or pixelating the content itself can be matched against guesses. */
export function meanColour(pixels: Uint8ClampedArray): Colour {
  const sums: Colour = [0, 0, 0];
  for (let at = 0; at < pixels.length; at += 4) for (const channel of [0, 1, 2] as const) sums[channel] += pixels[at + channel]!;
  const count = Math.max(1, pixels.length / 4);
  return [sums[0] / count, sums[1] / count, sums[2] / count];
}

export function frostGrid({ width, height }: Size): { columns: number; rows: number } {
  const tile = clamp(Math.min(width, height) / 3, 10, 40);
  return { columns: Math.max(2, Math.round(width / tile)), rows: Math.max(2, Math.round(height / tile)) };
}

/** Tiles a little lighter and darker than the colour, so that it reads as
 * hidden rather than as empty. The pattern depends on the place alone. */
export function frost(colour: Colour, columns: number, rows: number): Uint8ClampedArray<ArrayBuffer> {
  const tiles = new Uint8ClampedArray(columns * rows * 4);
  for (let index = 0; index < columns * rows; index += 1) {
    const shade = ((index % columns) * 37 + Math.floor(index / columns) * 59) % 45 - 22;
    for (const channel of [0, 1, 2] as const) tiles[index * 4 + channel] = clamp(colour[channel], 40, 215) + shade;
    tiles[index * 4 + 3] = 255;
  }
  return tiles;
}

/** The panel size that shows a picture at its own size, with room for the tools.
 * The native side keeps it within the screen. */
export function markupPanelSize({ width, height }: Size, pixelRatio: number): Size {
  const ratio = pixelRatio > 0 ? pixelRatio : 1;
  return { width: Math.max(560, Math.ceil(width / ratio) + 32), height: Math.max(420, Math.ceil(height / ratio) + 154) };
}

function blur(pen: Pen, area: Area) {
  const { columns, rows } = frostGrid(area);
  const small = document.createElement('canvas');
  small.width = columns;
  small.height = rows;
  const smallPen = small.getContext('2d');
  if (!smallPen) throw new Error('No drawing surface.');
  const { data } = pen.getImageData(area.x, area.y, area.width, area.height);
  smallPen.putImageData(new ImageData(frost(meanColour(data), columns, rows), columns, rows), 0, 0);
  pen.save();
  pen.imageSmoothingEnabled = true;
  pen.imageSmoothingQuality = 'high';
  // Nothing underneath: a soft edge must not let the original through.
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

/** Where the keyboard is, in both colours so that it shows on any picture. */
export function drawCross(pen: Pen, at: Point, picture: Size) {
  const arm = lineWidth(picture) * 5;
  pen.save();
  strokeTwice(pen, Math.max(1, lineWidth(picture) / 2), () => {
    pen.moveTo(at.x - arm, at.y);
    pen.lineTo(at.x + arm, at.y);
    pen.moveTo(at.x, at.y - arm);
    pen.lineTo(at.x, at.y + arm);
  });
  pen.restore();
}

/** One press of an arrow key moves a hundredth of the picture, or a pixel with Shift. */
export function stepFrom(at: Point, key: string, fine: boolean, { width, height }: Size): Point | null {
  const step = fine ? 1 : Math.max(1, Math.round(Math.max(width, height) / 100));
  const move = { ArrowLeft: [-1, 0], ArrowRight: [1, 0], ArrowUp: [0, -1], ArrowDown: [0, 1] }[key];
  return move ? { x: clamp(at.x + move[0]! * step, 0, width), y: clamp(at.y + move[1]! * step, 0, height) } : null;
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
