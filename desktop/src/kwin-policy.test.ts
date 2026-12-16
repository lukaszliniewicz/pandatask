import { readFileSync } from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';
import { describe, expect, it } from 'vitest';

const script = readFileSync(path.resolve('src-tauri/src/kwin_policy.js'), 'utf8');
// The app ID under test comes from identity.json so this file names no
// build-specific identity and runs unchanged in the public tree.
const appId = (JSON.parse(readFileSync(path.resolve('identity.json'), 'utf8')) as { appId: string }).appId;
const main = (overrides = {}) => ({
  pid: 1234, resourceClass: appId, caption: 'Pandatask Capture',
  frameGeometry: { x: 400, y: 100, width: 380, height: 420 },
  keepAbove: false, noBorder: false, skipTaskbar: false, skipPager: false, ...overrides,
});

function apply(windows: ReturnType<typeof main>[], { above = true, activate = true, area = { x: 0, y: 28, width: 1920, height: 1052 } } = {}) {
  const workspace = { stackingOrder: windows, activeWindow: { pid: 9999 } as { pid: number }, clientArea: () => area };
  vm.runInNewContext(script, { workspace, KWin: { MaximizeArea: 2 }, capturePolicy: { pid: 1234, appId, above, activate } });
  return workspace;
}

describe('KDE Capture window policy isolation', () => {
  it('pins and activates the own main window', () => {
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

  it('supports the explicit disposable fixture title', () => {
    const window = main({ caption: '[Fixture] Pandatask Capture — local only' });
    expect(apply([window]).activeWindow).toBe(window);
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

  it('keeps an already contained widget in place', () => {
    const window = main();
    const geometry = window.frameGeometry;
    apply([window]);
    expect(window.frameGeometry).toBe(geometry);
  });
});
