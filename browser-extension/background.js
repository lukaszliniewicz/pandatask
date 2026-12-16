import { browserCall, storageSet, supportsActionOpenPopup } from './common.js';
import { createContextCapture, clearContextCaptures, loadTabCapture, tabCaptureKey, MENU_IDS } from './context-capture.js';

const ext = globalThis.browser ?? globalThis.chrome;
const pending = new Map();
async function registerMenus() {
  await browserCall('contextMenus', 'removeAll');
  for (const [id, title, contexts] of [
    [MENU_IDS.page, 'Create a Pandatask task…', ['page', 'selection', 'link', 'image', 'video', 'audio', 'frame']],
    [MENU_IDS.note, 'Keep a Pandatask note…', ['page', 'selection', 'link', 'image', 'video', 'audio', 'frame']],
  ]) {
    await browserCall('contextMenus', 'create', { id, title, contexts, documentUrlPatterns: ['http://*/*', 'https://*/*'] });
  }
}
function openCapture(info, tab) {
  const capture = createContextCapture(info, tab);
  if (!capture || !Number.isSafeInteger(tab?.id) || tab.id < 0) return Promise.resolve();
  // Firefox 140-148 requires this call before any await loses the user gesture.
  let opened;
  try {
    // Below Chromium 127 there is no action.openPopup; the badge fallback below handles it.
    opened = supportsActionOpenPopup(globalThis.navigator?.userAgent, typeof ext.action?.openPopup === 'function')
      ? browserCall('action', 'openPopup', Number.isSafeInteger(tab.windowId) ? { windowId: tab.windowId } : {})
      : Promise.reject(new Error('This browser version does not support opening the popup.'));
  } catch (error) {
    opened = Promise.reject(error);
  }
  // Expired records are removed before the quota-sensitive staging write.
  const saved = (async () => {
    await clearContextCaptures({ expiredOnly: true });
    await storageSet({ [capture.key]: capture.record,
      [tabCaptureKey(tab.id)]: { id: capture.id, sourceUrl: capture.record.sourceUrl } });
  })();
  // The popup handshake waits until both cleanup and this tab's staging write finish.
  pending.set(tab.id, saved);
  return Promise.all([saved, opened.catch(async () => {
    await saved;
    // Some browser surfaces decline auto-opening. Keep the source ready on the icon.
    await browserCall('action', 'setBadgeText', { tabId: tab.id, text: '1' });
    await browserCall('action', 'setTitle', { tabId: tab.id, title: 'Capture ready — click to review in Pandatask' });
  })]).finally(() => {
    if (pending.get(tab.id) === saved) pending.delete(tab.id);
  });
}
// Register synchronously so a cold MV3 worker can receive the click that woke it.
ext.runtime.onInstalled.addListener(() => registerMenus().catch(() => console.error('Pandatask capture menus could not be registered.')));
ext.runtime.onStartup.addListener(() => registerMenus().catch(() => console.error('Pandatask capture menus could not be registered.')));
ext.contextMenus.onClicked.addListener((info, tab) => openCapture(info, tab).catch(() => console.error('Pandatask capture popup could not be opened.')));
ext.runtime.onMessage.addListener((message, sender, respond) => {
  // Only our extension popup can ask for staged context; never expose it to pages.
  if (sender.id !== ext.runtime.id || sender.url?.split('?')[0] !== ext.runtime.getURL('popup.html') || message?.type !== 'pandatask.captureContext') return false;
  if (!Number.isSafeInteger(message.tabId) || message.tabId < 0) return false;
  void (async () => {
    await pending.get(message.tabId);
    const captureId = await loadTabCapture(message.tabId, message.sourceUrl);
    await browserCall('action', 'setBadgeText', { tabId: message.tabId, text: '' });
    await browserCall('action', 'setTitle', { tabId: message.tabId, title: 'Capture to Pandatask' });
    return { captureId };
  })().then(respond, () => respond({ error: 'The capture could not be loaded. Right-click the source and try again.' }));
  return true; // Keep callback responses compatible with Chromium before version 146.
});
