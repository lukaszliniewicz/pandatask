import assert from 'node:assert/strict';
import { test } from 'node:test';
import { setImmediate } from 'node:timers/promises';
import { createPendingCaptureStore, pendingCaptureKey, pendingCaptureAgeDays, isPendingCaptureStale } from '../shared/notes/pending-captures.js';

const clone = (value) => structuredClone(value);

/** Minimal IDB event/transaction adapter with atomic staged writes. */
function fakeIndexedDB() {
  const databases = new Map();
  const waiting = new Set();
  const factory = {
    openCalls: 0,
    transactionCount: 0,
    pauseCompletion: false,
    failNextPut: false,
    failNextAccountQuery: false,
    failDeleteKey: null,
    open(name, version) {
      this.openCalls += 1;
      const request = {};
      queueMicrotask(() => {
        let state = databases.get(name);
        const upgrading = !state;
        if (!state) {
          state = { version, records: new Map(), hasStore: false, hasIndex: false };
          databases.set(name, state);
        }
        const handle = {
          closed: false,
          objectStoreNames: { contains: (storeName) => storeName === 'captures' && state.hasStore },
          createObjectStore(storeName, options) {
            assert.equal(storeName, 'captures');
            assert.deepEqual(options, { keyPath: 'key' });
            state.hasStore = true;
            return upgradeStore;
          },
          transaction(storeName, mode) {
            if (this.closed || storeName !== 'captures') {
              throw new Error('Closed or missing store');
            }
            factory.transactionCount += 1;
            return makeTransaction(state, mode);
          },
          close() { this.closed = true; },
        };
        factory.lastConnection = handle;
        const upgradeStore = {
          indexNames: { contains: (indexName) => indexName === 'account' && state.hasIndex },
          createIndex(indexName, keyPath, options) {
            assert.equal(indexName, 'account');
            assert.equal(keyPath, 'account');
            assert.deepEqual(options, { unique: false });
            state.hasIndex = true;
          },
        };
        request.result = handle;
        request.transaction = { objectStore: () => upgradeStore, abort: () => {} };
        if (upgrading) {
          request.onupgradeneeded?.();
        }
        request.onsuccess?.();
      });
      return request;
    },
    flushCompletes() {
      for (const tx of [...waiting]) {
        tx.complete();
      }
    },
  };

  function makeTransaction(state, mode) {
    const staged = new Map([...state.records].map(([key, value]) => [key, clone(value)]));
    let pending = 0;
    let finished = false;
    let completionScheduled = false;
    const tx = {
      oncomplete: null,
      onerror: null,
      onabort: null,
      abort() {
        if (finished) return;
        finished = true;
        waiting.delete(this);
        queueMicrotask(() => this.onabort?.());
      },
      complete() {
        if (finished || pending !== 0) return;
        finished = true;
        waiting.delete(this);
        if (mode === 'readwrite') {
          state.records = staged;
        }
        this.oncomplete?.();
      },
      objectStore(storeName) {
        assert.equal(storeName, 'captures');
        return {
          get(key) { return requestFor(() => staged.get(key) ? clone(staged.get(key)) : undefined); },
          put(record) {
            assert.equal(mode, 'readwrite');
            const cloned = clone(record);
            return requestFor(() => {
              if (factory.failNextPut) {
                factory.failNextPut = false;
                throw new Error('QuotaExceededError');
              }
              staged.set(cloned.key, cloned);
              return cloned.key;
            });
          },
          delete(key) {
            assert.equal(mode, 'readwrite');
            return requestFor(() => {
              if (factory.failDeleteKey === key) {
                factory.failDeleteKey = null;
                throw new Error('Delete failed');
              }
              return staged.delete(key);
            });
          },
          index(indexName) {
            assert.equal(indexName, 'account');
            assert.equal(state.hasIndex, true);
            return {
              getAll(account) {
                return requestFor(() => [...staged.values()]
                  .filter((record) => record.account === account).map(clone));
              },
              getAllKeys(account) {
                return requestFor(() => {
                  if (factory.failNextAccountQuery) {
                    factory.failNextAccountQuery = false;
                    throw new Error('Account query failed');
                  }
                  return [...staged.values()]
                    .filter((record) => record.account === account).map((record) => record.key);
                });
              },
            };
          },
        };
      },
    };

    function scheduleCompletion() {
      if (finished || pending > 0 || completionScheduled) return;
      completionScheduled = true;
      queueMicrotask(() => {
        completionScheduled = false;
        if (finished || pending > 0) return;
        if (factory.pauseCompletion) {
          waiting.add(tx);
        } else {
          tx.complete();
        }
      });
    }

    function requestFor(operation) {
      const request = { result: undefined, onsuccess: null, onerror: null };
      pending += 1;
      queueMicrotask(() => {
        if (finished) return;
        try {
          request.result = operation();
          request.onsuccess?.();
          pending -= 1;
          scheduleCompletion();
        } catch {
          request.onerror?.();
          tx.onerror?.();
          tx.abort();
        }
      });
      return request;
    }
    factory.lastTransaction = tx;
    return tx;
  }

  return factory;
}

const intent = (account, captureId, payload = { noteRequest: { content: 'draft' }, assets: [], progress: {} }) => ({ account, captureId, payload });

test('identity key is collision-safe and validates bounded identity', () => {
  assert.notEqual(pendingCaptureKey('site:one', 'capture01'), pendingCaptureKey('site', 'one:capture01'));
  assert.equal(pendingCaptureKey('site:user', 'Capture_01'), '["site:user","Capture_01"]');
  assert.throws(() => pendingCaptureKey('', 'capture01'), /Invalid pending capture identity/);
  assert.throws(() => pendingCaptureKey('x'.repeat(2049), 'capture01'), /Invalid pending capture identity/);
  assert.throws(() => pendingCaptureKey('account', 'bad key!'), /Invalid pending capture identity/);
});

test('age helpers flag records older than 30 days without treating future or invalid stamps as aged', () => {
  const day = 24 * 60 * 60 * 1000;
  const now = Date.parse('2026-12-12T00:00:00Z');
  const record = (offset) => ({ createdAt: new Date(now - offset).toISOString(), updatedAt: new Date(now - offset).toISOString() });
  assert.equal(pendingCaptureAgeDays(record(0), now), 0);
  assert.equal(isPendingCaptureStale(record(0), now), false);
  assert.equal(pendingCaptureAgeDays(record(30 * day), now), 30);
  assert.equal(isPendingCaptureStale(record(30 * day), now), false);
  assert.equal(isPendingCaptureStale(record(30 * day + 1), now), true);
  assert.equal(pendingCaptureAgeDays(record(45 * day), now), 45);
  assert.equal(isPendingCaptureStale(record(45 * day), now), true);
  assert.equal(pendingCaptureAgeDays(record(-day), now), 0);
  assert.equal(isPendingCaptureStale(record(-day), now), false);
  assert.equal(pendingCaptureAgeDays({ createdAt: 'not a date' }, now), 0);
  assert.equal(isPendingCaptureStale({ createdAt: 'not a date' }, now), false);
  assert.equal(pendingCaptureAgeDays({}, now), 0);
  assert.equal(pendingCaptureAgeDays({ updatedAt: new Date(now - 3 * day).toISOString() }, now), 3);
});

test('account isolation, old records, upsert, and reloaded store instance', async () => {
  const indexedDB = fakeIndexedDB();
  const first = createPendingCaptureStore({ indexedDB });
  await first.put({ ...intent('site:user-a', 'capture01'), createdAt: '2020-01-01T00:00:00Z', updatedAt: '2020-01-01T00:00:00Z' });
  await first.put(intent('site:user-b', 'capture01', { noteRequest: { content: 'other' } }));
  await first.put({ ...intent('site:user-a', 'capture02'), updatedAt: '2026-10-06T00:00:00Z' });
  assert.equal((await first.list('site:user-a')).length, 2);
  assert.deepEqual((await first.list('site:user-a')).map((record) => record.captureId), ['capture02', 'capture01']);
  assert.equal((await first.get('site:user-b', 'capture01')).payload.noteRequest.content, 'other');
  await first.put(intent('site:user-a', 'capture01', { noteRequest: { content: 'edited' }, assets: [{ bytes: new Uint8Array([1, 2]) }] }));
  const revised = await first.get('site:user-a', 'capture01');
  assert.equal(revised.createdAt, '2020-01-01T00:00:00.000Z');
  assert.equal(revised.payload.noteRequest.content, 'edited');
  assert.deepEqual([...revised.payload.assets[0].bytes], [1, 2]);
  await first.close();
  const reloaded = createPendingCaptureStore({ indexedDB });
  assert.equal((await reloaded.get('site:user-a', 'capture01')).payload.noteRequest.content, 'edited');
  await reloaded.remove('site:user-a', 'capture01');
  assert.equal(await reloaded.get('site:user-a', 'capture01'), null);
  assert.notEqual(await reloaded.get('site:user-b', 'capture01'), null);
  await reloaded.close();
});

test('failed upsert preserves prior record and rejects without private details', async () => {
  const indexedDB = fakeIndexedDB();
  const store = createPendingCaptureStore({ indexedDB });
  await store.put(intent('private-account', 'capture01', { secret: 'original' }));
  indexedDB.failNextPut = true;
  await assert.rejects(store.put(intent('private-account', 'capture01', { secret: 'replacement' })), (error) =>
    !error.message.includes('private-account') && !error.message.includes('replacement'));
  assert.equal((await store.get('private-account', 'capture01')).payload.secret, 'original');
  await assert.rejects(store.put(intent('private-account', 'capture01', { secret: 'uncloneable', callback: () => {} })),
    /Pending capture storage is unavailable/);
  assert.equal((await store.get('private-account', 'capture01')).payload.secret, 'original');
  await store.close();
});

test('replace upserts and deletes in one account-scoped transaction', async () => {
  const indexedDB = fakeIndexedDB();
  const store = createPendingCaptureStore({ indexedDB });
  await store.put(intent('private-account', 'capture01', { text: 'original' }));
  const before = indexedDB.transactionCount;

  await store.replace('private-account', 'capture01', {
    ...intent('private-account', 'repair-0001', { text: 'repaired' }),
  });

  assert.equal(indexedDB.transactionCount, before + 1);
  assert.equal(await store.get('private-account', 'capture01'), null);
  assert.equal((await store.get('private-account', 'repair-0001')).payload.text, 'repaired');
  await store.close();
});

test('replace rejects cross-account identities and rolls back on either write failure', async () => {
  const indexedDB = fakeIndexedDB();
  const store = createPendingCaptureStore({ indexedDB });
  await store.put(intent('private-account', 'capture01', { text: 'original' }));
  const replacement = intent('private-account', 'repair-0001', { text: 'replacement' });

  await assert.rejects(store.replace('private-account', 'capture01', {
    ...replacement,
    account: 'other-account',
  }), /cannot be replaced across accounts/);
  assert.equal((await store.get('private-account', 'capture01')).payload.text, 'original');
  assert.equal(await store.get('private-account', 'repair-0001'), null);

  indexedDB.failNextPut = true;
  await assert.rejects(store.replace('private-account', 'capture01', replacement), /Pending capture storage is unavailable/);
  assert.equal((await store.get('private-account', 'capture01')).payload.text, 'original');
  assert.equal(await store.get('private-account', 'repair-0001'), null);

  indexedDB.failDeleteKey = pendingCaptureKey('private-account', 'capture01');
  await assert.rejects(store.replace('private-account', 'capture01', replacement), /Pending capture storage is unavailable/);
  assert.equal((await store.get('private-account', 'capture01')).payload.text, 'original');
  assert.equal(await store.get('private-account', 'repair-0001'), null);
  await store.close();
});

test('write acknowledgment waits for transaction completion', async () => {
  const indexedDB = fakeIndexedDB();
  const store = createPendingCaptureStore({ indexedDB });
  indexedDB.pauseCompletion = true;
  let settled = false;
  const writing = store.put(intent('account', 'capture01')).then(() => { settled = true; });
  await setImmediate();
  assert.equal(settled, false);
  indexedDB.flushCompletes();
  await writing;
  assert.equal(settled, true);
  indexedDB.pauseCompletion = false;
  assert.notEqual(await store.get('account', 'capture01'), null);
  await store.close();
});

test('clearAccount deletes only exact-account captures, including the zero-record case', async () => {
  const indexedDB = fakeIndexedDB();
  const store = createPendingCaptureStore({ indexedDB });
  await store.put(intent('site:user', 'capture01'));
  await store.put(intent('site:user', 'capture02'));
  await store.put(intent('site:user-more', 'capture01'));
  await store.put(intent('site:other', 'capture01'));
  assert.equal(await store.clearAccount('site:missing'), undefined);
  assert.equal((await store.list('site:user')).length, 2);
  assert.equal(await store.clearAccount('site:user'), undefined);
  assert.deepEqual(await store.list('site:user'), []);
  assert.notEqual(await store.get('site:user-more', 'capture01'), null);
  assert.notEqual(await store.get('site:other', 'capture01'), null);
  await assert.rejects(store.clearAccount(''), /Invalid pending capture identity/);
  await assert.rejects(store.clearAccount('x'.repeat(2049)), /Invalid pending capture identity/);
  await store.close();
});

test('clearAccount acknowledges completion and aborted or failed clears retain all captures', async () => {
  const indexedDB = fakeIndexedDB();
  const store = createPendingCaptureStore({ indexedDB });
  await store.put(intent('private-account', 'capture01', { secret: 'first' }));
  await store.put(intent('private-account', 'capture02', { secret: 'second' }));
  await store.put(intent('private-account-more', 'capture01', { secret: 'other' }));

  indexedDB.failNextAccountQuery = true;
  await assert.rejects(store.clearAccount('private-account'), /^Error: Pending capture storage is unavailable\.$/);
  assert.equal((await store.list('private-account')).length, 2);

  indexedDB.failDeleteKey = pendingCaptureKey('private-account', 'capture02');
  await assert.rejects(store.clearAccount('private-account'), /^Error: Pending capture storage is unavailable\.$/);
  assert.deepEqual((await store.list('private-account')).map((record) => record.payload.secret).sort(), ['first', 'second']);

  indexedDB.pauseCompletion = true;
  let settled = false;
  const aborted = store.clearAccount('private-account').then(() => { settled = true; });
  await setImmediate();
  assert.equal(settled, false);
  indexedDB.lastTransaction.abort();
  await assert.rejects(aborted, /^Error: Pending capture storage is unavailable\.$/);
  assert.equal(settled, false);
  indexedDB.pauseCompletion = false;
  assert.equal((await store.list('private-account')).length, 2);

  indexedDB.pauseCompletion = true;
  settled = false;
  const clearing = store.clearAccount('private-account').then(() => { settled = true; });
  await setImmediate();
  assert.equal(settled, false);
  indexedDB.flushCompletes();
  await clearing;
  assert.equal(settled, true);
  indexedDB.pauseCompletion = false;
  assert.deepEqual(await store.list('private-account'), []);
  assert.equal((await store.get('private-account-more', 'capture01')).payload.secret, 'other');
  await store.close();
});

test('unavailable and blocked opens reject safely', async () => {
  const unavailable = createPendingCaptureStore({ indexedDB: undefined });
  await assert.rejects(unavailable.list('account'), /Pending capture storage is unavailable/);
  const blocked = createPendingCaptureStore({ indexedDB: { open: () => {
    const request = {};
    queueMicrotask(() => request.onblocked?.());
    return request;
  } } });
  await assert.rejects(blocked.get('account', 'capture01'), /Pending capture storage is unavailable/);
});

test('versionchange closes cached connection and next call reopens it', async () => {
  const indexedDB = fakeIndexedDB();
  const store = createPendingCaptureStore({ indexedDB });
  await store.put(intent('account', 'capture01'));
  const initialOpenCalls = indexedDB.openCalls;
  // A version change is normally delivered by the browser to the active DB handle.
  // The adapter exposes the active handle through the most recent open request.
  const connection = indexedDB.lastConnection;
  connection.onversionchange();
  assert.notEqual(await store.get('account', 'capture01'), null);
  assert.equal(indexedDB.openCalls, initialOpenCalls + 1);
  await store.close();
});
