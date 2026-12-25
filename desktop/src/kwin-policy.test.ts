import { readFileSync } from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';
import { describe, expect, it } from 'vitest';

const script = readFileSync(path.resolve('src-tauri/src/kwin_policy.js'), 'utf8');
// The app ID under test comes from identity.json so this file names no
// build-specific identity and runs unchanged in the public tree.
const appId = (JSON.parse(readFileSync(path.resolve('identity.json'), 'utf8')) as { appId: string }).appId;
const PANEL = 'Pandatask Capture panel';
const TOOLBAR = 'Pandatask Capture';
// The toolbar is a circle of 40 in the middle of a window of 600.
const MARGIN = 280;
const around = (x: number, y: number) => ({ x: x - MARGIN, y, width: 40 + 2 * MARGIN, height: 40 });
const main = (overrides = {}) => ({
  pid: 1234, resourceClass: appId, caption: PANEL,
  frameGeometry: { x: 400, y: 100, width: 380, height: 420 },
  keepAbove: false, noBorder: false, skipTaskbar: false, skipPager: false, ...overrides,
});

function apply(windows: ReturnType<typeof main>[], { above = true, activate = true, beside = false, caption = PANEL, area = { x: 0, y: 28, width: 1920, height: 1052 } } = {}) {
  const workspace = { stackingOrder: windows, activeWindow: { pid: 9999 } as { pid: number }, clientArea: () => area };
  vm.runInNewContext(script, { workspace, KWin: { MaximizeArea: 2 }, capturePolicy: { pid: 1234, appId, caption, toolbarCaption: TOOLBAR, toolbarMargin: MARGIN, above, activate, beside } });
  return workspace;
}

describe('KDE Capture window policy isolation', () => {
  it('pins and activates the window it was asked for', () => {
    const window = main();
    expect(apply([window]).activeWindow).toBe(window);
    expect(window).toMatchObject({ keepAbove: true, noBorder: true, skipTaskbar: true, skipPager: true });
  });

  it('does not touch another process advertising the same app ID', () => {
    const window = main({ pid: 9876 });
    expect(apply([window]).activeWindow.pid).toBe(9999);
    expect(window.keepAbove).toBe(false);
  });

  it('requires the canonical app ID as well as the own PID', () => {
    const window = main({ resourceClass: 'another-application' });
    expect(apply([window]).activeWindow.pid).toBe(9999);
    expect(window.skipTaskbar).toBe(false);
  });

  it('leaves native screenshot overlays alone and targets the main window', () => {
    const overlay = main({ caption: 'Pandatask Capture — select an area' });
    const window = main();
    expect(apply([overlay, window]).activeWindow).toBe(window);
    expect(overlay).toMatchObject({ keepAbove: false, noBorder: false, skipTaskbar: false });
  });

  it('honours an unpinned preference without activating the passive toolbar', () => {
    const window = main({ keepAbove: true });
    expect(apply([window], { above: false, activate: false }).activeWindow.pid).toBe(9999);
    expect(window).toMatchObject({ keepAbove: false, skipTaskbar: true, skipPager: true });
  });

  it('changes only the window named by its caption', () => {
    const panel = main();
    const toolbar = main({ caption: TOOLBAR });
    expect(apply([panel, toolbar], { caption: TOOLBAR, activate: false }).activeWindow.pid).toBe(9999);
    expect(toolbar.keepAbove).toBe(true);
    expect(panel).toMatchObject({ keepAbove: false, noBorder: false });
  });

  it('recontains an expanded note at the bottom-right without changing its size', () => {
    const window = main({ frameGeometry: { x: 1682, y: 1036, width: 380, height: 420 } });
    apply([window]);
    expect(window.frameGeometry).toEqual({ x: 1540, y: 660, width: 380, height: 420 });
  });

  it('uses the current display work area with a negative origin and panel', () => {
    const window = main({ frameGeometry: { x: -5, y: -20, width: 380, height: 420 } });
    apply([window], { area: { x: -1920, y: 28, width: 1920, height: 1052 } });
    expect(window.frameGeometry).toEqual({ x: -380, y: 28, width: 380, height: 420 });
  });

  it('fits an oversized remembered editor into the usable display', () => {
    const window = main({ frameGeometry: { x: 1800, y: 1000, width: 1600, height: 1400 } });
    apply([window]);
    expect(window.frameGeometry).toEqual({ x: 320, y: 28, width: 1600, height: 1052 });
  });

  describe('opening the panel against the toolbar', () => {
    const place = (x: number, y: number, size = { width: 440, height: 480 }, area?: { x: number; y: number; width: number; height: number }) => {
      const panel = main({ frameGeometry: { x: 5, y: 5, ...size } });
      const toolbar = main({ caption: TOOLBAR, frameGeometry: around(x, y) });
      apply([toolbar, panel], { beside: true, ...(area ? { area } : {}) });
      expect(toolbar.frameGeometry).toEqual(around(x, y));
      return panel.frameGeometry;
    };
    it('opens below it, in line with its outer edge', () => {
      expect(place(100, 100)).toEqual({ x: 100, y: 148, width: 440, height: 480 });
      expect(place(1600, 100)).toEqual({ x: 1200, y: 148, width: 440, height: 480 });
    });
    it('opens above it near the bottom of the display', () => {
      expect(place(100, 1000)).toEqual({ x: 100, y: 512, width: 440, height: 480 });
    });
    it('stands next to it when neither fits', () => {
      expect(place(100, 500, { width: 440, height: 900 })).toEqual({ x: 148, y: 180, width: 440, height: 900 });
      expect(place(1600, 500, { width: 440, height: 900 })).toEqual({ x: 1152, y: 180, width: 440, height: 900 });
    });
    it('stays on the display the toolbar is on', () => {
      expect(place(-300, 60, undefined, { x: -1920, y: 0, width: 1920, height: 1080 })).toEqual({ x: -700, y: 108, width: 440, height: 480 });
    });
    it('is left where it is when the toolbar is not there', () => {
      const panel = main();
      const geometry = panel.frameGeometry;
      apply([panel], { beside: true });
      expect(panel.frameGeometry).toBe(geometry);
    });
  });

  it('lets the circle reach every edge while its empty part hangs over, and no further', () => {
    const settle = (x: number, y: number) => {
      const toolbar = main({ caption: TOOLBAR, frameGeometry: around(x, y) });
      apply([toolbar], { caption: TOOLBAR, activate: false });
      return toolbar.frameGeometry;
    };
    for (const [x, y] of [[0, 28], [1880, 1040], [0, 1040], [1880, 28], [900, 500]]) expect(settle(x, y)).toEqual(around(x, y));
    expect(settle(-30, 10)).toEqual(around(0, 28));
    expect(settle(1915, 1075)).toEqual(around(1880, 1040));
  });

  it('keeps an already contained widget in place', () => {
    const window = main();
    const geometry = window.frameGeometry;
    apply([window]);
    expect(window.frameGeometry).toBe(geometry);
  });
});
