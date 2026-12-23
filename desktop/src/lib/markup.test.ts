import { describe, expect, it } from 'vitest';
import { areaOf, averageBlocks, blurGrid, isDrawn, lineWidth, markupPanelSize, textSize, textStart } from './markup';

const picture = { width: 1200, height: 800 };

describe('marks on a screenshot', () => {
  it('keeps an area in whole pixels inside the picture, however it was dragged', () => {
    expect(areaOf({ x: 100.6, y: 90.2 }, { x: 40.4, y: 10.9 }, picture)).toEqual({ x: 40, y: 10, width: 61, height: 81 });
    expect(areaOf({ x: -30, y: 700 }, { x: 60, y: 5000 }, picture)).toEqual({ x: 0, y: 700, width: 60, height: 100 });
    expect(areaOf({ x: -30, y: -30 }, { x: -5, y: -5 }, picture)).toEqual({ x: 0, y: 0, width: 0, height: 0 });
  });

  it('takes a click for a click, not for a mark', () => {
    expect(isDrawn('box', { x: 10, y: 10 }, { x: 12, y: 11 }, picture)).toBe(false);
    expect(isDrawn('blur', { x: 10, y: 10 }, { x: 200, y: 12 }, picture)).toBe(false);
    expect(isDrawn('arrow', { x: 10, y: 10 }, { x: 60, y: 10 }, picture)).toBe(true);
    expect(isDrawn('highlight', { x: 10, y: 10 }, { x: 60, y: 40 }, picture)).toBe(true);
  });

  it('scales lines and letters with the picture, within limits', () => {
    expect(lineWidth({ width: 300, height: 120 })).toBe(2);
    expect(lineWidth(picture)).toBe(4);
    expect(lineWidth({ width: 7680, height: 4320 })).toBe(10);
    expect(textSize({ width: 300, height: 120 })).toBe(12);
    expect(textSize(picture)).toBe(24);
  });

  it('starts words where they still fit', () => {
    expect(textStart({ x: 100, y: 200 }, picture)).toEqual({ x: 100, y: 200 });
    expect(textStart({ x: 1190, y: 799 }, picture)).toEqual({ x: 900, y: 768.8 });
    expect(textStart({ x: 5, y: 5 }, { width: 40, height: 10 })).toEqual({ x: 5, y: 0 });
  });

  it('blurs in blocks larger than the letters they cover', () => {
    // One line of ordinary text becomes one row of blocks.
    expect(blurGrid({ width: 200, height: 24 })).toEqual({ columns: 10, rows: 1 });
    expect(blurGrid({ width: 10, height: 10 })).toEqual({ columns: 1, rows: 1 });
    expect(blurGrid({ width: 1280, height: 640 })).toEqual({ columns: 20, rows: 10 });
  });

  it('leaves nothing of a block but its mean colour', () => {
    // Two blocks of two pixels: black and white, then red and red.
    const pixels = new Uint8ClampedArray([0, 0, 0, 255, 255, 255, 255, 255, 200, 0, 0, 255, 200, 0, 0, 255]);
    expect([...averageBlocks(pixels, { width: 4, height: 1 }, 2, 1)]).toEqual([128, 128, 128, 255, 200, 0, 0, 255]);
    const swapped = new Uint8ClampedArray([255, 255, 255, 255, 0, 0, 0, 255, 200, 0, 0, 255, 200, 0, 0, 255]);
    expect(averageBlocks(swapped, { width: 4, height: 1 }, 2, 1)).toEqual(averageBlocks(pixels, { width: 4, height: 1 }, 2, 1));
  });

  it('asks for a panel that shows the picture at its own size', () => {
    expect(markupPanelSize({ width: 1600, height: 1000 }, 2)).toEqual({ width: 832, height: 654 });
    expect(markupPanelSize({ width: 80, height: 40 }, 1)).toEqual({ width: 560, height: 420 });
    expect(markupPanelSize(picture, 0)).toEqual({ width: 1232, height: 954 });
  });
});
