import assert from 'node:assert/strict';
import { test } from 'node:test';
import { setImmediate } from 'node:timers/promises';
import { createContextCapture, MENU_IDS } from '../browser-extension/context-capture.js';
import { DRAFT_TTL } from '../browser-extension/capture-model.js';

const copy = (value) => structuredClone(value);

function hasUnpairedSurrogate(value) {
  for (let index = 0; index < value.length; index += 1) {
    const unit = value.charCodeAt(index);
    if (unit >= 0xd800 && unit <= 0xdbff) {
      const low = value.charCodeAt(index + 1);
      if (low < 0xdc00 || low > 0xdfff) return true;
      index += 1;
    } else if (unit >= 0xdc00 && unit <= 0xdfff) {
      return true;
    }
  }
  return false;
}

function makeBrowser({ initial = {}, quotaFailure = false, stageGate = null } = {}) {
  const state = copy(initial);
  const events = [];
  const listeners = {};
  const browser = {
    runtime: {
      id: 'pandatask-test-extension',
      getURL: (path) => `moz-extension://pandatask-test-extension/${path}`,
      onInstalled: { addListener: (listener) => { listeners.installed = listener; } },
      onStartup: { addListener: (listener) => { listeners.startup = listener; } },
      onMessage: { addListener: (listener) => { listeners.message = listener; } },
    },
    contextMenus: {
      onClicked: { addListener: (listener) => { listeners.clicked = listener; } },
      removeAll: async () => {},
      create: () => {},
    },
    action: {
      openPopup: async () => { events.push('openPopup'); },
      setBadgeText: async () => {},
      setTitle: async () => {},
    },
    storage: {
      local: {
        async get(keys) {
          events.push(keys === null ? 'get:all' : 'get:keys');
          if (keys === null) return copy(state);
          return Object.fromEntries(keys.filter((key) => Object.hasOwn(state, key)).map((key) => [key, copy(state[key])]));
        },
        async remove(keys) {
          events.push('remove');
          for (const key of keys) delete state[key];
        },
        async set(values) {
          const staging = Object.keys(values).some((key) => key.startsWith('pandataskContextCapture:'));
          events.push(staging ? 'stage' : 'set');
          if (staging && quotaFailure) throw new Error('QuotaExceededError');
          if (staging && stageGate) await stageGate.promise;
          Object.assign(state, copy(values));
        },
      },
    },
  };
  return { browser, events, listeners, state };
}

test('context capture preserves top-level and distinct frame provenance with code-point limits', () => {
  const title = `${'p'.repeat(254)}🧠x`;
  const belowLimit = '🧠'.repeat(12000);
  const capture = createContextCapture({
    menuItemId: MENU_IDS.note,
    pageUrl: 'https://example.test/page',
    frameUrl: 'https://frames.example.test/embed',
    selectionText: belowLimit,
  }, { id: 7, windowId: 3, url: 'https://tab.example.test/', title });

  assert.equal(capture.record.sourceUrl, 'https://example.test/page');
  assert.equal(capture.record.frameUrl, 'https://frames.example.test/embed');
  assert.equal([...capture.record.selectedText].length, 12000);
  assert.equal(capture.record.selectionTruncated, false);
  assert.equal([...capture.record.sourceTitle].length, 255);
  assert.equal(hasUnpairedSurrogate(capture.record.sourceTitle), false);

  const overLimit = createContextCapture({
    menuItemId: MENU_IDS.note,
    pageUrl: 'https://example.test/page',
    frameUrl: 'https://example.test/page',
    selectionText: '🧠'.repeat(20001),
  }, { id: 8, title: 'Page' });
  assert.equal(overLimit.record.sourceUrl, 'https://example.test/page');
  assert.equal(Object.hasOwn(overLimit.record, 'frameUrl'), false);
  assert.equal([...overLimit.record.selectedText].length, 20000);
  assert.equal(overLimit.record.selectionTruncated, true);
  assert.equal(JSON.parse(JSON.stringify(overLimit.record)).selectedText, overLimit.record.selectedText);

  const frameOnly = createContextCapture({
    menuItemId: MENU_IDS.note,
    frameUrl: 'https://frames.example.test/only',
    selectionText: 'Frame text',
  }, { id: 9, title: 'Tab' });
  assert.equal(frameOnly.record.sourceUrl, '');
  assert.equal(frameOnly.record.frameUrl, 'https://frames.example.test/only');
});

test('background opens the popup synchronously, cleans expiry before staging, and gates the handshake', async () => {
  const expiredId = '12345678-1234-1234-1234-123456789abc';
  const expiredKey = `pandataskContextCapture:${expiredId}`;
  const pointerKey = 'pandataskContextTab:12';
  const gate = {};
  gate.promise = new Promise((resolve) => { gate.resolve = resolve; });
  const fake = makeBrowser({
    initial: {
      [expiredKey]: { createdAt: Date.now() - DRAFT_TTL - 1, sourceUrl: 'https://old.example/' },
      [pointerKey]: { id: expiredId, sourceUrl: 'https://old.example/' },
    },
    stageGate: gate,
  });
  globalThis.browser = fake.browser;
  try {
    await import('../browser-extension/background.js?context-boundary=staging');
    const click = fake.listeners.clicked({
      menuItemId: MENU_IDS.note,
      pageUrl: 'https://example.test/page',
      frameUrl: 'https://frame.example.test/',
      selectionText: 'Selected passage',
    }, { id: 12, windowId: 4, url: 'https://example.test/page', title: 'Page' });

    assert.deepEqual(fake.events, ['openPopup', 'get:all']);
    assert.equal(fake.listeners.message({
      type: 'pandatask.captureContext', tabId: 12, sourceUrl: 'https://example.test/page',
    }, {
      id: fake.browser.runtime.id,
      url: fake.browser.runtime.getURL('popup.html'),
    }, () => {}), true);
    for (let attempt = 0; attempt < 5 && !fake.events.includes('stage'); attempt += 1) {
      await setImmediate();
    }
    assert.equal(fake.events.includes('stage'), true);
    assert.equal(fake.events[0], 'openPopup');
    assert.equal(fake.events[1], 'get:all');
    assert.deepEqual(fake.events.slice(2, fake.events.indexOf('stage')), ['remove', 'remove']);
    assert.equal(fake.state[expiredKey], undefined);
    assert.equal(fake.state[pointerKey], undefined);

    let response;
    fake.listeners.message({
      type: 'pandatask.captureContext', tabId: 12, sourceUrl: 'https://example.test/page',
    }, {
      id: fake.browser.runtime.id,
      url: fake.browser.runtime.getURL('popup.html'),
    }, (value) => { response = value; });
    await setImmediate();
    assert.equal(response, undefined);
    gate.resolve();
    await click;
    await setImmediate();
    assert.equal(typeof response.captureId, 'string');
  } finally {
    delete globalThis.browser;
  }
});

test('quota failure happens after expired cleanup and leaves no false tab staging', async () => {
  const expiredId = '12345678-1234-1234-1234-123456789abc';
  const expiredKey = `pandataskContextCapture:${expiredId}`;
  const pointerKey = 'pandataskContextTab:13';
  const fake = makeBrowser({
    initial: {
      [expiredKey]: { createdAt: Date.now() - DRAFT_TTL - 1, sourceUrl: 'https://old.example/' },
      [pointerKey]: { id: expiredId, sourceUrl: 'https://old.example/' },
    },
    quotaFailure: true,
  });
  globalThis.browser = fake.browser;
  const originalConsoleError = console.error;
  console.error = () => {};
  try {
    await import('../browser-extension/background.js?context-boundary=quota');
    const click = fake.listeners.clicked({
      menuItemId: MENU_IDS.note,
      pageUrl: 'https://example.test/page',
      selectionText: '',
    }, { id: 13, windowId: 4, url: 'https://example.test/page', title: 'Page' });
    await click;

    assert.deepEqual(fake.events, ['openPopup', 'get:all', 'remove', 'remove', 'stage']);
    assert.equal(fake.state[expiredKey], undefined);
    assert.equal(fake.state[pointerKey], undefined);
    assert.equal(Object.keys(fake.state).some((key) => key.startsWith('pandataskContextCapture:')), false);
  } finally {
    console.error = originalConsoleError;
    delete globalThis.browser;
  }
});
