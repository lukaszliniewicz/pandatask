// Canonical shared pending-capture store. Generated addon copy: browser-extension/pending-captures.js.
/** Durable, account-scoped Note capture intents shared by the app and add-on. */

const STORE_NAME = 'captures';
const ACCOUNT_INDEX = 'account';
const CAPTURE_ID_PATTERN = /^[A-Za-z0-9._:-]{8,128}$/;
const GENERIC_FAILURE = 'Pending capture storage is unavailable.';

function validateAccount(account) {
  if (typeof account !== 'string' || account.length === 0 || account.length > 2048) {
    throw new TypeError('Invalid pending capture identity.');
  }
}

function validateIdentity(account, captureId) {
  validateAccount(account);
  if (typeof captureId !== 'string' || !CAPTURE_ID_PATTERN.test(captureId)) {
    throw new TypeError('Invalid pending capture identity.');
  }
}

function storageError() {
  return new Error(GENERIC_FAILURE);
}

function isoTimestamp(value) {
  if (typeof value !== 'string' || !/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,3})?Z$/.test(value)) {
    throw new TypeError('Invalid pending capture record.');
  }
  const date = new Date(value);
  if (Number.isNaN(date.getTime()) || date.toISOString().slice(0, 19) !== value.slice(0, 19)) {
    throw new TypeError('Invalid pending capture record.');
  }
  return date.toISOString();
}

function publicRecord(stored) {
  if (!stored) {
    return null;
  }
  return {
    account: stored.account,
    captureId: stored.captureId,
    createdAt: stored.createdAt,
    updatedAt: stored.updatedAt,
    payload: stored.payload,
  };
}

/** Return an unambiguous key for one account and capture ID. */
export function pendingCaptureKey(account, captureId) {
  validateIdentity(account, captureId);
  return JSON.stringify([account, captureId]);
}

const PENDING_CAPTURE_STALE_DAYS = 30;
const DAY_MS = 24 * 60 * 60 * 1000;

function recordTime(record) {
  const stamp = record?.createdAt ?? record?.updatedAt;
  const time = typeof stamp === 'string' ? Date.parse(stamp) : Number.NaN;
  return Number.isFinite(time) ? time : null;
}

/** Whole days since a pending capture was created. Invalid or future stamps count as new. */
export function pendingCaptureAgeDays(record, now = Date.now()) {
  const time = recordTime(record);
  if (time === null || !Number.isFinite(now)) return 0;
  return Math.max(0, Math.floor((now - time) / DAY_MS));
}

/** Whether a pending capture is older than the stale threshold. Nothing is removed on this basis. */
export function isPendingCaptureStale(record, now = Date.now()) {
  const time = recordTime(record);
  return time !== null && Number.isFinite(now) && now - time > PENDING_CAPTURE_STALE_DAYS * DAY_MS;
}

/** Open a versioned IndexedDB store. Stale captures are flagged by callers, never deleted here. */
export function createPendingCaptureStore({ indexedDB = globalThis.indexedDB, databaseName = 'pandatask-note-captures-v1' } = {}) {
  if (typeof databaseName !== 'string' || databaseName.length === 0) {
    throw new TypeError('Invalid pending capture storage configuration.');
  }

  let database = null;
  let opening = null;

  async function openDatabase() {
    if (database) {
      return database;
    }
    if (opening) {
      return opening;
    }
    if (!indexedDB || typeof indexedDB.open !== 'function') {
      throw storageError();
    }

    opening = new Promise((resolve, reject) => {
      let settled = false;
      let request;
      try {
        request = indexedDB.open(databaseName, 1);
      } catch {
        reject(storageError());
        return;
      }

      request.onupgradeneeded = () => {
        try {
          const db = request.result;
          const store = db.objectStoreNames.contains(STORE_NAME)
            ? request.transaction.objectStore(STORE_NAME)
            : db.createObjectStore(STORE_NAME, { keyPath: 'key' });
          if (!store.indexNames.contains(ACCOUNT_INDEX)) {
            store.createIndex(ACCOUNT_INDEX, ACCOUNT_INDEX, { unique: false });
          }
        } catch {
          try {
            request.transaction.abort();
          } catch {
            // The open error event supplies the generic failure below.
          }
        }
      };
      request.onerror = () => {
        if (!settled) {
          settled = true;
          reject(storageError());
        }
      };
      request.onblocked = () => {
        if (!settled) {
          settled = true;
          reject(storageError());
        }
      };
      request.onsuccess = () => {
        const db = request.result;
        if (settled) {
          db.close();
          return;
        }
        if (!db.objectStoreNames.contains(STORE_NAME)) {
          db.close();
          settled = true;
          reject(storageError());
          return;
        }
        db.onversionchange = () => {
          db.close();
          if (database === db) {
            database = null;
          }
        };
        database = db;
        settled = true;
        resolve(db);
      };
    });

    try {
      return await opening;
    } finally {
      opening = null;
    }
  }

  async function transaction(mode, operation) {
    const db = await openDatabase();
    return new Promise((resolve, reject) => {
      let tx;
      let result;
      let settled = false;
      try {
        tx = db.transaction(STORE_NAME, mode);
      } catch {
        db.close();
        if (database === db) {
          database = null;
        }
        reject(storageError());
        return;
      }
      const fail = () => {
        if (!settled) {
          settled = true;
          reject(storageError());
        }
      };
      tx.onabort = fail;
      tx.onerror = fail;
      tx.oncomplete = () => {
        if (!settled) {
          settled = true;
          resolve(result);
        }
      };
      try {
        operation(tx.objectStore(STORE_NAME), (value) => {
          result = value;
        }, tx);
      } catch {
        try {
          tx.abort();
        } catch {
          fail();
        }
      }
    });
  }

  async function put(record) {
    let account;
    let captureId;
    let payload;
    let createdAt;
    let updatedAt;
    try {
      account = record.account;
      captureId = record.captureId;
      payload = record.payload;
      createdAt = record.createdAt;
      updatedAt = record.updatedAt;
    } catch {
      throw new TypeError('Invalid pending capture record.');
    }
    if (!record || typeof record !== 'object' || Array.isArray(record) ||
        !payload || typeof payload !== 'object') {
      throw new TypeError('Invalid pending capture record.');
    }
    const key = pendingCaptureKey(account, captureId);
    const suppliedCreatedAt = createdAt === undefined ? null : isoTimestamp(createdAt);
    const suppliedUpdatedAt = updatedAt === undefined ? null : isoTimestamp(updatedAt);

    await transaction('readwrite', (store, setResult, tx) => {
      const lookup = store.get(key);
      lookup.onsuccess = () => {
        const now = new Date().toISOString();
        const saved = {
          key,
          account,
          captureId,
          createdAt: suppliedCreatedAt ?? lookup.result?.createdAt ?? now,
          updatedAt: suppliedUpdatedAt ?? now,
          payload,
        };
        try {
          store.put(saved);
          setResult(undefined);
        } catch {
          tx.abort();
        }
      };
    });
  }

  async function get(account, captureId) {
    const key = pendingCaptureKey(account, captureId);
    return transaction('readonly', (store, setResult) => {
      const request = store.get(key);
      request.onsuccess = () => setResult(publicRecord(request.result));
    });
  }

  async function list(account) {
    validateAccount(account);
    return transaction('readonly', (store, setResult) => {
      const request = store.index(ACCOUNT_INDEX).getAll(account);
      request.onsuccess = () => {
        const records = request.result
          .filter((item) => item.account === account)
          .map(publicRecord)
          .sort((left, right) => right.updatedAt.localeCompare(left.updatedAt) ||
            left.captureId.localeCompare(right.captureId));
        setResult(records);
      };
    });
  }

  async function remove(account, captureId) {
    const key = pendingCaptureKey(account, captureId);
    await transaction('readwrite', (store) => {
      store.delete(key);
    });
  }

  async function replace(account, oldCaptureId, newRecord) {
    validateIdentity(account, oldCaptureId);
    let newAccount;
    let newCaptureId;
    let payload;
    let createdAt;
    let updatedAt;
    try {
      newAccount = newRecord.account;
      newCaptureId = newRecord.captureId;
      payload = newRecord.payload;
      createdAt = newRecord.createdAt;
      updatedAt = newRecord.updatedAt;
    } catch {
      throw new TypeError('Invalid pending capture record.');
    }
    if (!newRecord || typeof newRecord !== 'object' || Array.isArray(newRecord) ||
        !payload || typeof payload !== 'object') {
      throw new TypeError('Invalid pending capture record.');
    }
    if (newAccount !== account) {
      throw new TypeError('Pending captures cannot be replaced across accounts.');
    }
    const newKey = pendingCaptureKey(newAccount, newCaptureId);
    const oldKey = pendingCaptureKey(account, oldCaptureId);
    if (newKey === oldKey) {
      throw new TypeError('A replacement requires a fresh capture identity.');
    }
    const suppliedCreatedAt = createdAt === undefined ? null : isoTimestamp(createdAt);
    const suppliedUpdatedAt = updatedAt === undefined ? null : isoTimestamp(updatedAt);

    await transaction('readwrite', (store, setResult, tx) => {
      const lookup = store.get(newKey);
      lookup.onsuccess = () => {
        const now = new Date().toISOString();
        const saved = {
          key: newKey,
          account,
          captureId: newCaptureId,
          createdAt: suppliedCreatedAt ?? lookup.result?.createdAt ?? now,
          updatedAt: suppliedUpdatedAt ?? now,
          payload,
        };
        try {
          store.put(saved);
          store.delete(oldKey);
          setResult(undefined);
        } catch {
          tx.abort();
        }
      };
    });
  }

  async function clearAccount(account) {
    validateAccount(account);
    await transaction('readwrite', (store, setResult, tx) => {
      const keys = store.index(ACCOUNT_INDEX).getAllKeys(account);
      keys.onsuccess = () => {
        try {
          for (const key of keys.result) {
            store.delete(key);
          }
          setResult(undefined);
        } catch {
          tx.abort();
        }
      };
    });
  }

  async function close() {
    if (opening) {
      try {
        await opening;
      } catch {
        // There is no open connection to close.
      }
    }
    if (database) {
      database.close();
      database = null;
    }
  }

  return { put, get, list, remove, replace, clearAccount, close };
}
