import { apiRequest, getSettings, requestSitePermission, revokeSitePermission, storageSet, storageRemove, validateSettings, writableBoards } from './common.js';
import { clearContextCaptures } from './context-capture.js';
const $ = (id) => document.getElementById(id);
const status = $('status');
let busy = false;
let existing = {};
const message = (text, error = false) => { status.textContent = text; status.classList.toggle('error', error); };
const updatePasswordField = () => {
  const field = $('app-password');
  // Never show the saved password. A blank field keeps the stored value on save.
  field.value = '';
  field.placeholder = existing.appPassword ? 'Saved password. Leave blank to keep it.' : '';
  field.required = !existing.appPassword;
};
const connection = () => {
  $('connection').textContent = existing.siteUrl ? `Connected as ${existing.username} on ${new URL(existing.siteUrl).host}` : 'Connect any WordPress site running Pandatask.';
  $('disconnect').hidden = !existing.siteUrl;
  $('forget-notes-choice').hidden = !existing.siteUrl;
  updatePasswordField();
};
$('settings-form').addEventListener('submit', async (event) => {
  event.preventDefault();
  if (busy) return;
  busy = true;
  $('settings-fields').disabled = true;
  message('Requesting site access, then testing the connection…');
  try {
    const appPassword = $('app-password').value || existing.appPassword || '';
    const settings = validateSettings({ siteUrl: $('site-url').value, username: $('username').value, appPassword });
    const permission = requestSitePermission(settings.siteUrl);
    if (!await permission) throw new Error('Site access was declined. Allow access to connect.');
    const boards = writableBoards(await apiRequest(settings, '/users/me/boards'));
    // Preserve the working connection until the replacement has passed its test.
    if (existing.siteUrl !== settings.siteUrl || existing.username !== settings.username) {
      await clearContextCaptures({ draftsOnly: true });
      await storageRemove(['pandataskDraft']);
    }
    await storageSet({ pandataskSettings: settings });
    existing = settings;
    $('site-url').value = settings.siteUrl;
    connection();
    message(`Connected and saved. My Inbox and ${boards.length} writable board${boards.length === 1 ? '' : 's'} available.`);
  } catch (error) { message(error.message || 'Could not connect.', true); }
  finally { busy = false; $('settings-fields').disabled = false; }
});
$('disconnect').addEventListener('click', async () => {
  if (busy) return;
  const discardNotes = $('forget-notes').checked;
  if (discardNotes && !globalThis.confirm('Discard all unfinished notes for this account on this device? Any part already saved to Pandatask will remain.')) return;
  busy = true;
  $('settings-fields').disabled = true;
  try {
    const siteUrl = existing.siteUrl;
    if (discardNotes) {
      const { createPendingCaptureStore } = await import('./pending-captures.js');
      const store = createPendingCaptureStore();
      try { await store.clearAccount(JSON.stringify([existing.siteUrl, existing.username])); }
      finally { await store.close(); }
    }
    await clearContextCaptures();
    await storageRemove(['pandataskSettings', 'pandataskDraft']);
    let revokeFailed = false;
    if (siteUrl) {
      try { revokeFailed = await revokeSitePermission(siteUrl) === false; }
      catch { revokeFailed = true; }
    }
    existing = {};
    $('settings-form').reset();
    connection();
    const revokedNote = !siteUrl ? '' : revokeFailed ? ' Site access could not be revoked automatically. Remove it in your browser’s add-on settings.' : ' Site access for that site was revoked.';
    message(`Saved credentials and task drafts removed. ${discardNotes ? 'Unfinished notes for this account were discarded.' : 'Unfinished notes are kept; reconnect this account to resume them.'} Revoke the Application Password in WordPress if you no longer need it.${revokedNote}`);
  } catch (error) { message(error.message, true); }
  finally { busy = false; $('settings-fields').disabled = false; }
});
try {
  existing = await getSettings();
  $('site-url').value = existing.siteUrl || '';
  $('username').value = existing.username || '';
  connection();
  $('settings-fields').disabled = false;
} catch (error) { $('connection').textContent = 'Settings unavailable'; message(error.message, true); $('settings-fields').disabled = false; }
