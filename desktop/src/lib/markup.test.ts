import { describe, expect, it } from 'vitest';
import { areaOf, frost, frostGrid, isDrawn, lineWidth, markupPanelSize, meanColour, stepFrom, textSize, textStart } from './markup';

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

  it('moves the keyboard’s place in steps, and stays in the picture', () => {
    expect(stepFrom({ x: 600, y: 400 }, 'ArrowRight', false, picture)).toEqual({ x: 612, y: 400 });
    expect(stepFrom({ x: 600, y: 400 }, 'ArrowUp', true, picture)).toEqual({ x: 600, y: 399 });
    expect(stepFrom({ x: 5, y: 795 }, 'ArrowLeft', false, picture)).toEqual({ x: 0, y: 795 });
    expect(stepFrom({ x: 5, y: 795 }, 'ArrowDown', false, picture)).toEqual({ x: 5, y: 800 });
    expect(stepFrom({ x: 5, y: 5 }, 'Tab', false, picture)).toBeNull();
  });

  it('keeps one mean colour of what a blur covers, and nothing else', () => {
    const black = [0, 0, 0, 255], white = [255, 255, 255, 255], red = [200, 0, 0, 255];
    const one = new Uint8ClampedArray([black, white, red, white].flat());
    const other = new Uint8ClampedArray([white, white, black, red].flat());
    expect(meanColour(one)).toEqual([177.5, 127.5, 127.5]);
    expect(meanColour(other)).toEqual(meanColour(one));
    expect(frost(meanColour(other), 4, 3)).toEqual(frost(meanColour(one), 4, 3));
  });

  it('covers opaquely, and shows on white and on black that something is hidden', () => {
    expect(frostGrid({ width: 200, height: 24 })).toEqual({ columns: 20, rows: 2 });
    expect(frostGrid({ width: 10, height: 10 })).toEqual({ columns: 2, rows: 2 });
    for (const colour of [[255, 255, 255], [0, 0, 0]] as [number, number, number][]) {
      const tiles = frost(colour, 6, 4);
      expect([...tiles].filter((_, at) => at % 4 === 3).every((alpha) => alpha === 255)).toBe(true);
      const shades = new Set([...tiles].filter((_, at) => at % 4 === 0));
      expect(shades.size).toBeGreaterThan(8);
      expect(shades.has(colour[0])).toBe(false);
    }
  });

  it('asks for a panel that shows the picture at its own size', () => {
    expect(markupPanelSize({ width: 1600, height: 1000 }, 2)).toEqual({ width: 832, height: 654 });
    expect(markupPanelSize({ width: 80, height: 40 }, 1)).toEqual({ width: 560, height: 420 });
    expect(markupPanelSize(picture, 0)).toEqual({ width: 1232, height: 954 });
  });
});
