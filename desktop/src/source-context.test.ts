import { readFileSync } from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';
import { describe, expect, it } from 'vitest';

const script = readFileSync(path.resolve('src-tauri/src/kwin_source.js'), 'utf8');
// The app ID under test comes from identity.json so this file names no
// build-specific identity and runs unchanged in the public tree.
const appId = (JSON.parse(readFileSync(path.resolve('identity.json'), 'utf8')) as { appId: string }).appId;
const window = (extra = {}) => Object.freeze({ pid: 5000, internalId: '{019cc779-cfd4-7431-95cf-3c33fd8f1195}', desktopFileName: 'firefox', caption: 'Public article — Firefox', ...extra });
function observe(active: ReturnType<typeof window> | null, details: boolean, reference?: { id: string; pid: number }, windows = active ? [active] : []) {
  let result: unknown;
  const workspace = Object.freeze({ activeWindow: active, stackingOrder: windows });
  vm.runInNewContext(script, { workspace, sourceRequest: { pid: 1234, appId, details, reference }, callDBus: (_destination: string, _path: string, _interface: string, _method: string, value: string) => { result = JSON.parse(value); } });
  return result;
}

describe('explicit foreground source observation', () => {
  it('retains only opaque window identity on pointer entry', () => {
    const source = window();
    expect(observe(source, false)).toEqual({ reference: { id: source.internalId, pid: 5000 } });
    expect(observe(source, true)).toEqual({ reference: { id: source.internalId, pid: 5000 }, application: 'firefox', caption: source.caption });
  });
  it('refuses own surfaces, popups, input methods and closed windows with a reason', () => {
    for (const extra of [{ pid: 1234 }, { desktopFileName: appId }]) {
      expect(observe(window(extra), true)).toEqual({ unavailable: 'own_window' });
    }
    for (const extra of [{ popupWindow: true }, { inputMethod: true }, { deleted: true }]) {
      expect(observe(window(extra), true)).toEqual({ unavailable: 'no_window' });
    }
    expect(observe(null, true)).toEqual({ unavailable: 'no_window' });
  });
  it('uses the exact short-lived window reference after toolbar activation', () => {
    const source = window();
    const own = window({ pid: 1234 });
    const reference = { id: source.internalId, pid: source.pid };
    expect(observe(own, true, reference, [own, source])).toMatchObject({ application: 'firefox', caption: source.caption });
    expect(observe(own, true, { ...reference, pid: 9999 }, [own, source])).toEqual({ unavailable: 'window_gone' });
    expect(observe(own, true, reference, [own])).toEqual({ unavailable: 'window_gone' });
  });
});
