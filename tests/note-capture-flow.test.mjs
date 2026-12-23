import assert from 'node:assert/strict';
import { test } from 'node:test';
import { setImmediate } from 'node:timers/promises';
import { capturePendingNote } from '../src/notes/captureNote.mjs';
import { capturePendingNote as captureSharedNote, noteCaptureRequest, noteCaptureReceipt, clipNoteText, prepareCaptureRepair, createPendingNoteAction } from '../shared/notes/note-capture.js';
import { capturePendingNote as captureAddonNote } from '../browser-extension/note-capture.js';

const copy = (value) => structuredClone(value);
const keyOf = (account, captureId) => JSON.stringify([account, captureId]);

function intent(overrides = {}) {
  return {
    account: 'site:user-a',
    captureId: 'capture-0001',
    payload: {
      kind: 'capture',
      noteRequest: { capture_id: 'capture-0001', content: 'original text' },
      assets: [],
      completedAssets: 0,
    },
    ...overrides,
  };
}

function memoryStore() {
  const records = new Map();
  const puts = [];
  const removes = [];
  let failPut = false;
  let failRemove = false;
  let holdNextPut = null;
  return {
    records,
    puts,
    removes,
    set failPut(value) { failPut = value; },
    set failRemove(value) { failRemove = value; },
    holdPut(promise) { holdNextPut = promise; },
    async put(record) {
      if (holdNextPut) {
        const wait = holdNextPut;
        holdNextPut = null;
        await wait;
      }
      if (failPut) {
        throw new Error('quota');
      }
      const saved = copy(record);
      puts.push(saved);
      records.set(keyOf(record.account, record.captureId), saved);
    },
    async get(account, captureId) {
      const found = records.get(keyOf(account, captureId));
      return found ? copy(found) : null;
    },
    async remove(account, captureId) {
      removes.push([account, captureId]);
      if (failRemove) {
        throw new Error('delete failed');
      }
      records.delete(keyOf(account, captureId));
    },
  };
}

function fakeApi({ onPost = () => { throw new Error('Unexpected POST'); }, onGet = () => { throw new Error('Unexpected GET'); } } = {}) {
  const calls = [];
  return {
    calls,
    async post(path, body) {
      calls.push({ method: 'POST', path, body: copy(body) });
      return onPost(path, body);
    },
    async get(path) {
      calls.push({ method: 'GET', path });
      return onGet(path);
    },
  };
}

test('durable put completes before REST; failed put sends nothing and removes nothing', async () => {
  const store = memoryStore();
  const unrelated = intent({ account: 'site:user-b' });
  await store.put(unrelated);
  let releasePut;
  store.holdPut(new Promise((resolve) => { releasePut = resolve; }));
  const apiClient = fakeApi({ onPost: () => ({ persisted: true, note: { id: 17, version: 1 } }) });
  const record = intent();
  let durableCalls = 0;
  const capture = capturePendingNote({
    apiClient,
    store,
    record,
    onDurable: () => { durableCalls += 1; },
    onConfirmed: async (note) => {
      assert.equal((await store.get(record.account, record.captureId)).payload.savedNoteId, note.id);
    },
  });
  await setImmediate();
  assert.equal(apiClient.calls.length, 0);
  assert.equal(durableCalls, 0);
  releasePut();
  assert.equal((await capture).id, 17);
  assert.equal(durableCalls, 2);
  assert.deepEqual(apiClient.calls[0], { method: 'POST', path: 'notes', body: record.payload.noteRequest });
  assert.deepEqual(store.removes, [[record.account, record.captureId]]);
  assert.notEqual(await store.get(unrelated.account, unrelated.captureId), null);

  const failingStore = memoryStore();
  failingStore.failPut = true;
  const unusedApi = fakeApi({ onPost: () => ({ persisted: true, note: { id: 18, version: 1 } }) });
  await assert.rejects(capturePendingNote({ apiClient: unusedApi, store: failingStore, record }));
  assert.equal(unusedApi.calls.length, 0);
  assert.equal(failingStore.removes.length, 0);
});

test('capture requires a real persisted note with positive safe IDs and version', async () => {
  const badReceipts = [
    { persisted: false, note: { id: 7, version: 1 } },
    { note: { id: 7, version: 1 } },
    { persisted: true, note: { id: 0, version: 1 } },
    { persisted: true, note: { id: 1.5, version: 1 } },
    { persisted: true, note: { id: Number.MAX_SAFE_INTEGER + 1, version: 1 } },
    { persisted: true, note: { id: 7, version: 0 } },
    { persisted: true, note: { id: 7, version: '1' } },
  ];
  for (const receipt of badReceipts) {
    const store = memoryStore();
    const record = intent();
    const apiClient = fakeApi({ onPost: () => receipt });
    await assert.rejects(capturePendingNote({ apiClient, store, record }));
    assert.notEqual(await store.get(record.account, record.captureId), null);
    assert.equal(store.removes.length, 0);
  }
});

test('capture saves the note ID before image dispatch and retains recoverable intent on checkpoint failure', async () => {
  const record = intent({ payload: {
    ...intent().payload,
    assets: [{ asset_capture_id: 'asset-key-0001', bytes: new Uint8Array([1]) }],
  } });
  const store = memoryStore();
  const apiClient = fakeApi({ async onPost(path) {
    if (path === 'notes') {
      return { persisted: true, note: { id: 27, version: 1 } };
    }
    assert.equal(path, 'notes/27/assets');
    const pending = await store.get(record.account, record.captureId);
    assert.equal(pending.payload.savedNoteId, 27);
    assert.equal(pending.payload.completedAssets, 0);
    throw new Error('image upload failed');
  } });
  await assert.rejects(capturePendingNote({ apiClient, store, record }), (error) => {
    assert.deepEqual(error.captureFailure, {
      stage: 'asset', status: 0, definitive: false, savedNoteId: 27,
    });
    return true;
  });
  const pending = await store.get(record.account, record.captureId);
  assert.equal(pending.payload.savedNoteId, 27);
  assert.equal(pending.payload.completedAssets, 0);
  assert.deepEqual(pending.payload.noteRequest, record.payload.noteRequest);
  assert.deepEqual(pending.payload.assets, record.payload.assets);
  assert.deepEqual(store.puts.map((saved) => saved.payload.savedNoteId), [undefined, 27, 27]);
  assert.equal(store.removes.length, 0);

  const failingStore = memoryStore();
  const durablePut = failingStore.put.bind(failingStore);
  let putCount = 0;
  failingStore.put = async (value) => {
    putCount += 1;
    if (putCount === 2) {
      throw new Error('checkpoint quota');
    }
    await durablePut(value);
  };
  const blockedApi = fakeApi({ onPost: () => ({ persisted: true, note: { id: 27, version: 1 } }) });
  await assert.rejects(capturePendingNote({ apiClient: blockedApi, store: failingStore, record }), (error) => {
    assert.deepEqual(error.captureFailure, {
      stage: 'checkpoint', status: 0, definitive: false, savedNoteId: 27,
    });
    return true;
  });
  assert.deepEqual(blockedApi.calls.map((call) => call.path), ['notes']);
  const recoverable = await failingStore.get(record.account, record.captureId);
  assert.equal(recoverable.account, record.account);
  assert.equal(recoverable.captureId, record.captureId);
  assert.deepEqual(recoverable.payload.noteRequest, record.payload.noteRequest);
  assert.deepEqual(recoverable.payload.assets, record.payload.assets);
  assert.equal(recoverable.payload.savedNoteId, undefined);
  assert.equal(recoverable.payload.completedAssets, 0);
  assert.deepEqual(recoverable.payload.failure, {
    stage: 'checkpoint', status: 0, definitive: false, savedNoteId: 27,
  });
  assert.equal(failingStore.removes.length, 0);
});

test('partial asset failure checkpoints only confirmed uploads and resumes with current version', async () => {
  const assets = [
    { asset_capture_id: 'asset-key-0001', filename: 'one.png', bytes: new Uint8Array([1]) },
    { asset_capture_id: 'asset-key-0002', filename: 'two.png', bytes: new Uint8Array([2]) },
  ];
  const record = intent({ payload: { ...intent().payload, assets } });
  const originalRequest = copy(record.payload.noteRequest);
  const originalAssets = copy(record.payload.assets);
  const store = memoryStore();
  let note = { id: 7, version: 1, content: 'original text' };
  let failSecond = true;
  const apiClient = fakeApi({ onGet(path) {
    assert.equal(path, 'notes/7');
    return { note: copy(note) };
  }, onPost(path, body) {
    if (path === 'notes') {
      return { persisted: true, replayed: note.version > 1, note: copy(note) };
    }
    assert.equal(path, 'notes/7/assets');
    if (body.asset_capture_id === 'asset-key-0002' && failSecond) {
      failSecond = false;
      throw new Error('network lost');
    }
    assert.equal(body.expected_version, note.version);
    note = { ...note, version: note.version + 1 };
    return { persisted: true, asset: { id: body.asset_capture_id === 'asset-key-0001' ? 11 : 12 }, note: copy(note) };
  } });

  await assert.rejects(capturePendingNote({ apiClient, store, record }), (error) => {
    assert.deepEqual(error.captureFailure, {
      stage: 'asset', status: 0, definitive: false, savedNoteId: 7,
    });
    return true;
  });
  const pending = await store.get(record.account, record.captureId);
  assert.equal(pending.payload.completedAssets, 1);
  assert.equal(pending.payload.savedNoteId, 7);
  assert.deepEqual(pending.payload.failure, {
    stage: 'asset', status: 0, definitive: false, savedNoteId: 7,
  });
  assert.deepEqual(pending.payload.noteRequest, originalRequest);
  assert.deepEqual(pending.payload.assets, originalAssets);
  assert.equal(store.removes.length, 0);
  assert.deepEqual(apiClient.calls.filter((call) => call.path === 'notes/7/assets').map((call) => call.body.asset_capture_id),
    ['asset-key-0001', 'asset-key-0002']);

  note = { ...note, version: 5, content: 'later body edit retained' };
  const completed = await capturePendingNote({ apiClient, store, record: pending });
  assert.equal(completed.content, 'later body edit retained');
  assert.equal(completed.version, 6);
  assert.deepEqual(apiClient.calls.filter((call) => call.path === 'notes').map((call) => call.body),
    [originalRequest]);
  assert.deepEqual(apiClient.calls.filter((call) => call.path === 'notes/7').map((call) => call.method), ['GET']);
  assert.deepEqual(apiClient.calls.filter((call) => call.path === 'notes/7/assets').map((call) =>
    [call.body.asset_capture_id, call.body.expected_version]), [
    ['asset-key-0001', 1], ['asset-key-0002', 2], ['asset-key-0002', 5],
  ]);
  assert.equal(await store.get(record.account, record.captureId), null);
});

test('asset commit followed by checkpoint failure replays the same asset identity without duplication', async () => {
  const record = intent({ payload: {
    ...intent().payload,
    assets: [{ asset_capture_id: 'asset-replay-0001', bytes: new Uint8Array([1, 2]) }],
  } });
  const store = memoryStore();
  const durablePut = store.put.bind(store);
  let puts = 0;
  store.put = async (value) => {
    puts += 1;
    if (puts === 3) throw new Error('checkpoint after remote asset commit');
    await durablePut(value);
  };
  let note = { id: 83, version: 1 };
  const remoteAssetIds = new Set();
  const assetAttempts = [];
  const apiClient = fakeApi({
    onGet(path) {
      assert.equal(path, 'notes/83');
      return { note: copy(note) };
    },
    onPost(path, body) {
      if (path === 'notes') return { persisted: true, note: copy(note) };
      assert.equal(path, 'notes/83/assets');
      assetAttempts.push({ id: body.asset_capture_id, version: body.expected_version });
      if (!remoteAssetIds.has(body.asset_capture_id)) {
        remoteAssetIds.add(body.asset_capture_id);
        note = { ...note, version: note.version + 1 };
      }
      return { persisted: true, asset: { id: 501 }, note: copy(note) };
    },
  });

  await assert.rejects(captureSharedNote({ apiClient, store, record }), (error) => {
    assert.deepEqual(error.captureFailure, {
      stage: 'checkpoint', status: 0, definitive: false, savedNoteId: 83,
    });
    return true;
  });
  const pending = await store.get(record.account, record.captureId);
  assert.equal(pending.payload.savedNoteId, 83);
  assert.equal(pending.payload.completedAssets, 0);
  assert.equal(pending.payload.failure.stage, 'checkpoint');
  assert.equal(pending.payload.failure.savedNoteId, 83);

  await captureSharedNote({ apiClient, store, record: pending });
  assert.deepEqual(assetAttempts, [
    { id: 'asset-replay-0001', version: 1 },
    { id: 'asset-replay-0001', version: 2 },
  ]);
  assert.equal(remoteAssetIds.size, 1);
  assert.equal(apiClient.calls.filter((call) => call.path === 'notes').length, 1);
  assert.equal(await store.get(record.account, record.captureId), null);
});

test('lost note receipt retries the identical intent and accepts durable replay without overwriting edits', async () => {
  const record = intent();
  const store = memoryStore();
  let call = 0;
  let note = { id: 19, version: 1, content: 'captured' };
  const apiClient = fakeApi({ onPost(path, body) {
    assert.equal(path, 'notes');
    assert.equal(body.capture_id, 'capture-0001');
    call += 1;
    if (call === 1) {
      throw new Error('response lost after server commit');
    }
    return { persisted: true, replayed: true, note: copy(note) };
  } });
  await assert.rejects(capturePendingNote({ apiClient, store, record }));
  assert.notEqual(await store.get(record.account, record.captureId), null);
  note = { ...note, version: 3, content: 'later edit' };
  const replayed = await capturePendingNote({ apiClient, store, record: await store.get(record.account, record.captureId) });
  assert.equal(replayed.content, 'later edit');
  assert.equal(replayed.version, 3);
  assert.deepEqual(apiClient.calls[0].body, apiClient.calls[1].body);
  assert.equal(await store.get(record.account, record.captureId), null);
});

test('assets-only intent starts with GET; each asset uses the current authoritative version', async () => {
  const record = intent({ payload: {
    kind: 'assets', savedNoteId: 31, completedAssets: 0,
    assets: [
      { asset_capture_id: 'asset-key-0001', bytes: new Uint8Array([1]) },
      { asset_capture_id: 'asset-key-0002', bytes: new Uint8Array([2]) },
    ],
  } });
  const store = memoryStore();
  let version = 4;
  const apiClient = fakeApi({
    onGet(path) {
      assert.equal(path, 'notes/31');
      return { note: { id: 31, version } }; // GET needs no persisted flag.
    },
    onPost(path, body) {
      assert.equal(path, 'notes/31/assets');
      assert.equal(body.expected_version, version);
      version += 1;
      return { persisted: true, asset: { id: version }, note: { id: 31, version } };
    },
  });
  const result = await capturePendingNote({ apiClient, store, record });
  assert.equal(result.version, 6);
  assert.deepEqual(apiClient.calls.map((call) => call.method), ['GET', 'POST', 'POST']);
  assert.deepEqual(store.puts.map((saved) => saved.payload.completedAssets), [0, 1, 2]);
  assert.equal(await store.get(record.account, record.captureId), null);
});

test('invalid asset receipts leave the checkpoint pending', async () => {
  const badReceipts = [
    { persisted: false, asset: { id: 1 }, note: { id: 41, version: 2 } },
    { persisted: true, asset: { id: 0 }, note: { id: 41, version: 2 } },
    { persisted: true, asset: { id: 1 }, note: { id: 99, version: 2 } },
    { persisted: true, asset: { id: 1 }, note: { id: 41, version: '2' } },
  ];
  for (const receipt of badReceipts) {
    const record = intent({ payload: { kind: 'assets', savedNoteId: 41, completedAssets: 0,
      assets: [{ asset_capture_id: 'asset-key-0001' }] } });
    const store = memoryStore();
    const apiClient = fakeApi({ onGet: () => ({ note: { id: 41, version: 1 } }), onPost: () => receipt });
    await assert.rejects(capturePendingNote({ apiClient, store, record }));
    assert.equal((await store.get(record.account, record.captureId)).payload.completedAssets, 0);
    assert.equal(store.removes.length, 0);
  }
});

test('publish retries unchanged request and requires persisted receipt', async () => {
  const publicationRequest = { capture_id: 'publish-0001', board_name: 'group_9', expected_version: 3 };
  const record = intent({ captureId: 'publish-0001', payload: {
    kind: 'publish', sourceNoteId: 51, publicationRequest, assets: [], completedAssets: 0,
  } });
  const store = memoryStore();
  let preview = true;
  const apiClient = fakeApi({ onPost(path) {
    assert.equal(path, 'notes/51/publish');
    if (preview) return { persisted: false, note: { id: 52, version: 1 } };
    return { persisted: true, replayed: true, note: { id: 52, version: 1 } };
  } });
  await assert.rejects(capturePendingNote({ apiClient, store, record }));
  assert.notEqual(await store.get(record.account, record.captureId), null);
  preview = false;
  assert.equal((await capturePendingNote({ apiClient, store, record: await store.get(record.account, record.captureId) })).id, 52);
  assert.deepEqual(apiClient.calls.map((call) => call.body), [publicationRequest, publicationRequest]);
  assert.equal(await store.get(record.account, record.captureId), null);
});

test('deletion failure after confirmed persistence reports failure and retains exact pending identity', async () => {
  const record = intent();
  const store = memoryStore();
  const other = intent({ account: 'site:user-b' });
  await store.put(other);
  store.failRemove = true;
  const apiClient = fakeApi({ onPost: () => ({ persisted: true, note: { id: 71, version: 1 } }) });
  await assert.rejects(capturePendingNote({ apiClient, store, record }), /delete failed/);
  assert.notEqual(await store.get(record.account, record.captureId), null);
  assert.notEqual(await store.get(other.account, other.captureId), null);
  assert.deepEqual(store.removes, [[record.account, record.captureId]]);
});

test('addon stores the context receipt before deleting a confirmed pending capture; failed receipt storage retains its retry', async () => {
  const record = { account: 'site:actor', captureId: 'receipt-order-0001', payload: { noteRequest: { capture_id: 'receipt-order-0001', content: 'Original text' }, assets: [] } };
  const events = [];
  const store = { put: async () => { events.push('pending'); }, remove: async () => { events.push('removed'); } };
  const apiClient = { post: async () => ({ persisted: true, note: { id: 91, version: 1 } }) };
  await captureAddonNote({ record, store, apiClient, onConfirmed: async (note) => { assert.equal(note.id, 91); events.push('receipt'); } });
  assert.deepEqual(events, ['pending', 'pending', 'receipt', 'removed']);
  events.length = 0;
  await assert.rejects(captureAddonNote({ record, store, apiClient, onConfirmed: async () => { throw new Error('Receipt storage failed'); } }), /Receipt storage failed/);
  assert.deepEqual(events, ['pending', 'pending', 'pending']);
});

test('request defaults to owner-private and context references cannot change audience', () => {
  const request = noteCaptureRequest({
    content: '0', title: '0', instructions: '0', projectId: '11', taskId: '22',
  }, 'capture-0001');
  assert.equal(request.capture_id, 'capture-0001');
  assert.equal(request.scope, 'private');
  assert.equal(Object.hasOwn(request, 'board_name'), false);
  assert.equal(request.content, '0');
  assert.equal(request.title, '0');
  assert.equal(request.instructions, '0');
  assert.equal(request.content_format, 'plain');
  assert.deepEqual(request.references, [
    { target_type: 'project', target_id: 11 },
    { target_type: 'task', target_id: 22 },
  ]);

  const shared = noteCaptureRequest({ destination: 'group_9', projectId: '11', taskId: '22' }, 'capture-0001');
  assert.equal(shared.scope, 'board');
  assert.equal(shared.board_name, 'group_9');
  assert.deepEqual(shared.references, request.references);
  assert.throws(() => noteCaptureRequest({ destination: 'user_42' }, 'capture-0001'));
  for (const projectId of [0, false, true, '0', '-1', '1.5', String(Number.MAX_SAFE_INTEGER + 1)]) {
    assert.throws(() => noteCaptureRequest({ projectId }, 'capture-0001'));
  }
  for (const taskId of [0, false, true, '0', '-1', '1.5', String(Number.MAX_SAFE_INTEGER + 1)]) {
    assert.throws(() => noteCaptureRequest({ taskId }, 'capture-0001'));
  }
  for (const omitted of [undefined, null, '']) {
    assert.deepEqual(noteCaptureRequest({ projectId: omitted, taskId: omitted }, 'capture-0001').references, []);
  }
});

test('request limits count Unicode characters and preserve the boundary value', () => {
  const symbol = '🧠';
  const base = { sourceUrl: 'https://example.test/page', includeUrl: true, includeSelection: true };
  assert.equal(noteCaptureRequest({ ...base, content: symbol.repeat(200000) }, 'capture-0001').content.length, 400000);
  assert.throws(() => noteCaptureRequest({ ...base, content: symbol.repeat(200001) }, 'capture-0001'));
  assert.equal([...noteCaptureRequest({ ...base, title: symbol.repeat(255) }, 'capture-0001').title].length, 255);
  assert.throws(() => noteCaptureRequest({ ...base, title: symbol.repeat(256) }, 'capture-0001'));
  assert.equal([...noteCaptureRequest({ ...base, instructions: symbol.repeat(10000) }, 'capture-0001').instructions].length, 10000);
  assert.throws(() => noteCaptureRequest({ ...base, instructions: symbol.repeat(10001) }, 'capture-0001'));
  assert.equal([...noteCaptureRequest({ ...base, selectedText: symbol.repeat(50000) }, 'capture-0001').sources[0].excerpt].length, 50000);
  assert.throws(() => noteCaptureRequest({ ...base, selectedText: symbol.repeat(50001) }, 'capture-0001'));
});

test('request retains page and distinct clicked source with timestamp but omits duplicate URL', () => {
  const base = {
    sourceUrl: 'https://example.test/page',
    sourceTitle: 'Page title',
    referenceUrl: 'https://example.test/linked',
    selectedText: 'Quoted source',
    includeUrl: true,
    includeSelection: true,
    capturedAt: '2026-10-06T00:00:00Z',
  };
  const request = noteCaptureRequest(base, 'capture-0001');
  assert.equal(request.sources.length, 2);
  assert.deepEqual(request.sources.map((source) => source.url), [
    'https://example.test/page', 'https://example.test/linked',
  ]);
  assert.equal(request.sources[0].title, 'Page title');
  assert.equal(request.sources[0].excerpt, 'Quoted source');
  assert.equal(request.sources[1].title, 'Clicked link or image');
  assert.deepEqual(request.sources.map((source) => source.captured_at),
    ['2026-10-06T00:00:00Z', '2026-10-06T00:00:00Z']);

  const duplicate = noteCaptureRequest({ ...base, referenceUrl: 'https://example.test/page' }, 'capture-0001');
  assert.equal(duplicate.sources.length, 1);
  const unchecked = noteCaptureRequest({ ...base, includeUrl: false, includeSelection: false }, 'capture-0001');
  assert.deepEqual(unchecked.sources, []);
  const selectionOnly = noteCaptureRequest({ ...base, includeUrl: false }, 'capture-0001');
  assert.deepEqual(selectionOnly.sources, [{
    kind: 'manual',
    namespace: 'browser',
    url: '',
    external_id: 'capture-0001:selection',
    title: 'Page title',
    excerpt: 'Quoted source',
    captured_at: '2026-10-06T00:00:00Z',
  }]);
  assert.deepEqual(noteCaptureRequest({ ...base, includeUrl: false }, 'capture-0001').sources,
    selectionOnly.sources);
  const noExcerpt = noteCaptureRequest({ ...base, includeSelection: false }, 'capture-0001');
  assert.equal(noExcerpt.sources[0].excerpt, '');
});

test('source URLs require HTTP(S), no credentials, and a bounded normalized URL', () => {
  const base = { includeUrl: true, sourceUrl: 'https://example.test/page' };
  assert.equal(noteCaptureRequest(base, 'capture-0001').sources[0].url, 'https://example.test/page');
  for (const sourceUrl of [
    'ftp://example.test/page',
    'javascript:alert(1)',
    'https://user:secret@example.test/page',
    `https://example.test/${'a'.repeat(2048)}`,
  ]) {
    assert.throws(() => noteCaptureRequest({ ...base, sourceUrl }, 'capture-0001'));
  }
  assert.throws(() => noteCaptureRequest({ ...base, referenceUrl: 'https://user:secret@example.test/linked' }, 'capture-0001'));
});

test('receipt requires confirmed safe IDs and only exposes a safe same-origin link', () => {
  const siteUrl = 'https://example.test/pandatask/';
  const accepted = noteCaptureReceipt({ id: 9, version: 2, title: '0', frontend_url: 'https://example.test/notes/9' }, siteUrl);
  assert.deepEqual(accepted, { id: 9, version: 2, title: '0', url: 'https://example.test/notes/9' });
  assert.equal(noteCaptureReceipt({ id: 9, version: 2, frontend_url: 'https://other.test/notes/9' }, siteUrl).url, '');
  assert.equal(noteCaptureReceipt({ id: 9, version: 2, frontend_url: 'https://user:secret@example.test/notes/9' }, siteUrl).url, '');
  assert.equal(noteCaptureReceipt({ id: 9, version: 2, frontend_url: 'javascript:alert(1)' }, siteUrl).url, '');
  assert.equal(noteCaptureReceipt({ id: 9, version: 2, frontend_url: 'http://example.test/notes/9' }, siteUrl).url, '');
  assert.equal(noteCaptureReceipt({ id: 9, version: 2 }, siteUrl).title, 'Note');
  assert.equal(noteCaptureReceipt({ id: 9, version: 2, title: '', display_title: 'Alpha note' }, siteUrl).title, 'Alpha note');
  assert.equal(noteCaptureReceipt({ id: 9, version: 2, title: 'Stored title', display_title: 'Alpha note' }, siteUrl).title, 'Alpha note');
  assert.equal(noteCaptureReceipt({ id: 9, version: 2, title: '' }, siteUrl).title, 'Note');
  for (const note of [
    { id: 0, version: 1 },
    { id: 1.5, version: 1 },
    { id: Number.MAX_SAFE_INTEGER + 1, version: 1 },
    { id: 9, version: 0 },
    { id: 9, version: '2' },
    { id: 9, version: Number.MAX_SAFE_INTEGER + 1 },
  ]) {
    assert.throws(() => noteCaptureReceipt(note, siteUrl));
  }
});

test('shared request keeps page, frame, and clicked sources distinct and attaches excerpt to its frame', () => {
  const request = noteCaptureRequest({
    sourceUrl: 'https://example.test/page',
    frameUrl: 'https://frames.example.test/article',
    referenceUrl: 'https://example.test/clicked',
    sourceTitle: 'Top-level page',
    selectedText: 'Frame passage',
    includeUrl: true,
    includeSelection: true,
    capturedAt: '2026-10-06T00:00:00Z',
  }, 'capture-0001');

  assert.deepEqual(request.sources.map(({ url }) => url), [
    'https://example.test/page',
    'https://frames.example.test/article',
    'https://example.test/clicked',
  ]);
  assert.equal(request.sources[0].excerpt, '');
  assert.equal(request.sources[1].excerpt, 'Frame passage');
  assert.equal(request.sources[2].excerpt, undefined);
  assert.deepEqual(request.sources.map((source) => source.captured_at), [
    '2026-10-06T00:00:00Z', '2026-10-06T00:00:00Z', '2026-10-06T00:00:00Z',
  ]);

  const duplicateFrame = noteCaptureRequest({
    sourceUrl: 'https://example.test/page',
    frameUrl: 'https://example.test/page',
    referenceUrl: 'https://example.test/page',
    selectedText: 'One source', includeUrl: true, includeSelection: true,
  }, 'capture-0001');
  assert.equal(duplicateFrame.sources.length, 1);
  assert.equal(duplicateFrame.sources[0].excerpt, 'One source');
});

test('clipNoteText counts code points and leaves JSON boundaries well formed', () => {
  assert.equal(clipNoteText('A🧠B', 2), 'A🧠');
  assert.equal(clipNoteText('A🧠B', 0), '');
  assert.equal(clipNoteText('A\ud83d', 10), 'A\ufffd');
  const clipped = clipNoteText('x🧠y', 2);
  const serialized = JSON.stringify({ excerpt: clipped });
  const encoded = new TextEncoder().encode(serialized);
  const decoded = new TextDecoder('utf-8', { fatal: true }).decode(encoded);
  assert.equal(JSON.parse(decoded).excerpt, clipped);
  assert.throws(() => clipNoteText('text', -1), RangeError);
});

test('definitive capture failures are repairable with a fresh immutable request identity', async () => {
  const record = intent({ payload: {
    kind: 'capture',
    noteRequest: { capture_id: 'capture-0001', title: 'Original', content: 'Body' },
    assets: [{ asset_capture_id: 'asset-key-0001', bytes: new Uint8Array([1]) }],
    completedAssets: 0,
  } });
  const store = memoryStore();
  const apiClient = fakeApi({ onPost() {
    const error = new Error('rejected');
    error.status = 422;
    throw error;
  } });
  await assert.rejects(captureSharedNote({ apiClient, store, record }), (error) => {
    assert.deepEqual(error.captureFailure, {
      stage: 'capture', status: 422, definitive: true,
    });
    return true;
  });
  const pending = await store.get(record.account, record.captureId);
  assert.deepEqual(pending.payload.failure, {
    stage: 'capture', status: 422, definitive: true,
  });
  const original = copy(pending);
  const repaired = prepareCaptureRepair(pending, { captureId: 'repair-0001' });
  assert.deepEqual(pending, original);
  assert.equal(repaired.captureId, 'repair-0001');
  assert.equal(repaired.payload.phase, 'draft');
  assert.equal(repaired.payload.noteRequest.capture_id, 'repair-0001');
  assert.equal(repaired.payload.noteRequest.title, 'Original');
  assert.deepEqual(repaired.payload.assets, record.payload.assets);
  assert.equal(Object.hasOwn(repaired.payload, 'failure'), false);
});

test('asset repair retains the saved note and only unfinished assets', () => {
  const record = intent({ payload: {
    kind: 'capture',
    noteRequest: { capture_id: 'capture-0001', content: 'Original' },
    savedNoteId: 77,
    completedAssets: 1,
    assets: [
      { asset_capture_id: 'asset-done-0001', bytes: new Uint8Array([1]) },
      { asset_capture_id: 'asset-reject-01', bytes: new Uint8Array([2]) },
      { asset_capture_id: 'asset-next-0001', bytes: new Uint8Array([3]) },
    ],
    failure: { stage: 'asset', status: 413, definitive: true, savedNoteId: 77 },
  } });
  const repaired = prepareCaptureRepair(record, { captureId: 'repair-0001' });
  assert.equal(repaired.payload.kind, 'assets');
  assert.equal(repaired.payload.savedNoteId, 77);
  assert.equal(repaired.payload.completedAssets, 0);
  assert.deepEqual(repaired.payload.assets.map((asset) => asset.asset_capture_id), [
    'asset-reject-01', 'asset-next-0001',
  ]);
  assert.equal(Object.hasOwn(repaired.payload, 'noteRequest'), false);

  const edited = prepareCaptureRepair(record, {
    captureId: 'repair-0002',
    assets: [{ asset_capture_id: 'asset-edited-001', bytes: new Uint8Array([9]) }],
  });
  assert.deepEqual(edited.payload.assets.map((asset) => asset.asset_capture_id), ['asset-edited-001']);
  assert.throws(() => prepareCaptureRepair(record, {
    captureId: 'repair-0003',
    assets: [{ asset_capture_id: 'asset-done-0001', bytes: new Uint8Array([8]) }],
  }), /already confirmed/);
});

test('uncertain and publication failures cannot enter capture repair', () => {
  const uncertain = intent({ payload: {
    ...intent().payload,
    failure: { stage: 'capture', status: 0, definitive: false },
  } });
  assert.throws(() => prepareCaptureRepair(uncertain, { captureId: 'repair-0001' }), /definitively rejected/);

  const publication = intent({ payload: {
    kind: 'publish',
    publicationRequest: { capture_id: 'capture-0001' },
    failure: { stage: 'publish', status: 409, definitive: true },
  } });
  assert.throws(() => prepareCaptureRepair(publication, { captureId: 'repair-0002' }), /Publication recovery/);
});

test('task action is durable before POST and lost receipts retry the exact request', async () => {
  const record = intent({ captureId: 'action-0001', payload: {
    kind: 'action', phase: 'pending', sourceNoteId: 72,
    actionRequest: {
      capture_id: 'action-0001', expected_version: 4, board_name: 'group_9',
      name: 'Follow up', description: 'Optional', project_id: 11,
    },
  } });
  const store = memoryStore();
  const events = [];
  const originalPut = store.put.bind(store);
  const originalRemove = store.remove.bind(store);
  store.put = async (value) => { events.push('put'); await originalPut(value); };
  store.remove = async (...args) => { events.push('remove'); await originalRemove(...args); };
  const request = copy(record.payload.actionRequest);
  let calls = 0;
  const apiClient = fakeApi({ onPost(path, body) {
    assert.equal(path, 'notes/72/actions');
    assert.deepEqual(body, request);
    calls += 1;
    events.push('post');
    if (calls === 1) throw new Error('receipt lost after acceptance');
    return { persisted: true, note: { id: 72, version: 5 }, task: { id: 91, name: 'Follow up' } };
  } });

  await assert.rejects(createPendingNoteAction({ apiClient, store, record }), (error) => {
    assert.deepEqual(error.captureFailure, {
      stage: 'capture', status: 0, definitive: false,
    });
    return true;
  });
  assert.deepEqual(events, ['put', 'post', 'put']);
  const pending = await store.get(record.account, record.captureId);
  assert.equal(pending.payload.kind, 'action');
  assert.deepEqual(pending.payload.actionRequest, request);
  assert.deepEqual(pending.payload.failure, { stage: 'capture', status: 0, definitive: false });

  events.length = 0;
  const result = await createPendingNoteAction({ apiClient, store, record: pending });
  assert.deepEqual(events, ['put', 'post', 'remove']);
  assert.equal(result.note.version, 5);
  assert.equal(result.task.id, 91);
  assert.deepEqual(apiClient.calls.map((call) => call.body), [request, request]);
  assert.equal(await store.get(record.account, record.captureId), null);
});
