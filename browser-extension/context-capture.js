import { storageGet, storageRemove, storageSet } from './common.js';
import { DRAFT_TTL, pageUrl } from './capture-model.js';
import { clipNoteText } from './note-capture.js';

export const MENU_IDS = { page: 'pandatask-capture-page', selection: 'pandatask-capture-selection', note: 'pandatask-capture-note' };
const PREFIX = 'pandataskContextCapture:';
const TAB_PREFIX = 'pandataskContextTab:';
export const tabCaptureKey = (tabId) => `${TAB_PREFIX}${tabId}`;

export async function loadTabCapture(tabId, sourceUrl) {
  const pointer = (await storageGet([tabCaptureKey(tabId)]))[tabCaptureKey(tabId)];
  if (!pointer || pointer.sourceUrl !== pageUrl(sourceUrl)) return null;
  try {
    const captured = await loadContextCapture(pointer.id);
    if (captured.record.completedAt) return null;
    return pointer.id;
  }
  catch { await storageRemove([tabCaptureKey(tabId)]); return null; }
}

const timestamp = (record) => record?.draft?.updatedAt ?? record?.createdAt;
const expired = (record, now) => !Number.isFinite(timestamp(record)) || now < timestamp(record) || now - timestamp(record) >= DRAFT_TTL;

export function createContextCapture(info, tab, now = Date.now()) {
  if (!Object.values(MENU_IDS).includes(info.menuItemId)) return null;
  const text = String(info.selectionText || '');
  const selectedText = clipNoteText(text, 20000);
  const sourceUrl = pageUrl(info.pageUrl) || pageUrl(tab?.url);
  const frameUrl = pageUrl(info.frameUrl);
  const id = crypto.randomUUID();
  return { id, key: `${PREFIX}${id}`, record: {
    createdAt: now, captureKind: info.menuItemId === MENU_IDS.note ? 'note' : 'task',
    sourceUrl,
    ...(frameUrl && frameUrl !== sourceUrl ? { frameUrl } : {}),
    referenceUrl: pageUrl(info.linkUrl) || pageUrl(info.srcUrl),
    sourceTitle: clipNoteText(String(tab?.title || ''), 255),
    selectedText, selectionTruncated: [...text].length > 20000,
    ...(Number.isSafeInteger(tab?.id) && tab.id >= 0 ? { tabId: tab.id } : {}),
    ...(Number.isSafeInteger(tab?.windowId) && tab.windowId >= 0 ? { windowId: tab.windowId } : {}),
  } };
}

// A confirmed context capture must not reopen as another unsaved note.
export async function completeContextCapture(id, noteReceipt = null) {
  if (!id) return;
  const key = `${PREFIX}${id}`;
  const stored = await storageGet([key]);
  if (stored[key]) await storageSet({ [key]: { ...stored[key], completedAt: Date.now(), ...(noteReceipt ? { noteReceipt } : {}) } });
}

export async function loadContextCapture(id, now = Date.now()) {
  if (!/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/i.test(id)) throw new Error('Invalid capture link. Return to the page and capture it again.');
  const key = `${PREFIX}${id}`;
  const record = (await storageGet([key]))[key];
  if (!record) throw new Error('This capture is no longer available. Return to the page and capture it again.');
  if (expired(record, now)) {
    await storageRemove([key]);
    throw new Error('This capture has expired. Return to the page and capture it again.');
  }
  if (typeof record.sourceUrl !== 'string' || typeof record.sourceTitle !== 'string' || typeof record.selectedText !== 'string') {
    throw new Error('Capture data is invalid. Return to the page and capture it again.');
  }
  const selectedText = clipNoteText(record.selectedText, 20000);
  const sourceTitle = clipNoteText(record.sourceTitle, 255);
  if (selectedText !== record.selectedText || (record.frameUrl !== undefined && (typeof record.frameUrl !== 'string' || (record.frameUrl && pageUrl(record.frameUrl) !== record.frameUrl) || record.frameUrl === record.sourceUrl))) {
    throw new Error('Capture data is invalid. Return to the page and capture it again.');
  }
  return { key, record: sourceTitle === record.sourceTitle ? record : { ...record, sourceTitle } };
}

export async function clearContextCaptures({ expiredOnly = false, draftsOnly = false, now = Date.now() } = {}) {
  const all = await storageGet(null);
  const keys = Object.keys(all).filter((key) => key.startsWith(PREFIX) && (!expiredOnly || expired(all[key], now)));
  const pointers = Object.keys(all).filter((key) => key.startsWith(TAB_PREFIX) && (!expiredOnly || !all[`${PREFIX}${all[key]?.id}`] || keys.includes(`${PREFIX}${all[key]?.id}`)));
  if (!draftsOnly && pointers.length) await storageRemove(pointers);
  if (!keys.length) return;
  if (draftsOnly) {
    // A first connection must preserve the source that prompted opening Settings.
    await storageSet(Object.fromEntries(keys.map((key) => [key, { ...all[key], draft: null }])));
  } else await storageRemove(keys);
}
