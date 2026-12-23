import { beforeEach, describe, expect, it, vi } from 'vitest';

const native = vi.hoisted(() => ({ label: '' }));
vi.mock('@tauri-apps/api/window', () => ({ getCurrentWindow: () => ({ label: native.label, onFocusChanged: async () => () => undefined }) }));
vi.mock('@tauri-apps/api/core', () => ({ invoke: () => new Promise(() => undefined) }));
vi.mock('@tauri-apps/api/event', () => ({ listen: async () => () => undefined }));

describe('each window loads its own page', () => {
  beforeEach(() => {
    vi.resetModules();
    document.body.innerHTML = '<div id="app"></div>';
  });

  it.each([
    ['main', 'Capture toolbar', 'Capture window controls'],
    ['panel', 'Capture window controls', 'Capture toolbar'],
  ])('%s', async (label, own, other) => {
    native.label = label;
    await import('./main');
    expect(document.querySelector(`#app [aria-label="${own}"]`)).not.toBeNull();
    expect(document.querySelector(`#app [aria-label="${other}"]`)).toBeNull();
  });
});
