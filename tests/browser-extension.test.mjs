import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { test } from 'node:test';
import { JSDOM } from 'jsdom';

const root = new URL('../browser-extension/', import.meta.url);
const moduleUrl = async (file) => `data:text/javascript;base64,${Buffer.from(await readFile(new URL(file, root), 'utf8')).toString('base64')}`;
const commonUrl = await moduleUrl('common.js');
const pickerUrl = await moduleUrl('destination-picker.js');
const commandsUrl = await moduleUrl('quick-commands.js');
const modelUrl = await moduleUrl('capture-model.js');
const noteCaptureUrl = new URL('note-capture.js', root).href;
const contextUrl = `data:text/javascript;base64,${Buffer.from((await readFile(new URL('context-capture.js', root), 'utf8')).replace("'./common.js'", JSON.stringify(commonUrl)).replace("'./capture-model.js'", JSON.stringify(modelUrl)).replace("'./note-capture.js'", JSON.stringify(noteCaptureUrl))).toString('base64')}`;
const contextModel = await import(contextUrl);
const common = await import(commonUrl);
const model = await import(modelUrl);
const pendingUrl = `data:text/javascript;base64,${Buffer.from(`export const createPendingCaptureStore = () => ({
  put: async (row) => globalThis.pandataskPendingFixture.set(JSON.stringify([row.account,row.captureId]),structuredClone({...row,updatedAt:row.updatedAt||new Date().toISOString()})),
  list: async (account) => [...globalThis.pandataskPendingFixture.values()].filter((row) => row.account===account).map((row)=>structuredClone(row)).sort((a,b)=>(b.updatedAt||'').localeCompare(a.updatedAt||'')),
  replace: async (account,id,row) => { globalThis.pandataskPendingFixture.set(JSON.stringify([account,row.captureId]),structuredClone(row)); globalThis.pandataskPendingFixture.delete(JSON.stringify([account,id])); return structuredClone(row); },
  remove: async (account,id) => globalThis.pandataskPendingFixture.delete(JSON.stringify([account,id])),
});
export const pendingCaptureAgeDays = (record, now = Date.now()) => { const time = Date.parse(record?.createdAt ?? record?.updatedAt ?? ''); return Number.isFinite(time) ? Math.max(0, Math.floor((now - time) / 86400000)) : 0; };
export const isPendingCaptureStale = (record, now = Date.now()) => { const time = Date.parse(record?.createdAt ?? record?.updatedAt ?? ''); return Number.isFinite(time) && now - time > 30 * 86400000; };`).toString('base64')}`;
const noteComposerUrl = `data:text/javascript;base64,${Buffer.from((await readFile(new URL('note-composer.js', root), 'utf8')).replace("'./common.js'", JSON.stringify(commonUrl)).replace("'./context-capture.js'", JSON.stringify(contextUrl)).replace("'./pending-captures.js'", JSON.stringify(pendingUrl)).replace("'./note-capture.js'", JSON.stringify(noteCaptureUrl)).replace("'./quick-commands.js'", JSON.stringify(commandsUrl))).toString('base64')}`;
const settings = { siteUrl: 'https://tasks.example.org', username: 'łuke', appPassword: 'demo password' };
const json = (payload, status = 200) => new Response(JSON.stringify(payload), { status, headers: { 'Content-Type': 'application/json' } });
const draft = { title: 'Read this', note: 'Next <step> & context', selectedText: '<script>alert(1)</script>\nquote', includeSelection: true, includeUrl: true, sourceUrl: 'https://example.org/article', sourceTitle: 'Article', destination: 'inbox' };

async function until(predicate) {
  for (let index = 0; index < 80; index++) {
    if (predicate()) return;
    await new Promise((resolve) => setTimeout(resolve, 5));
  }
  assert.fail('UI did not reach the expected state');
}
let fixtureNumber = 0;
async function ui(file, { stored = {}, pending = new Map(), captureId = null, stagedId = null, denied = false, restricted = false, selection = draft.selectedText, revokeFails = false, revokeReturnsFalse = false, request = (url) => url.includes('/projects') ? json({ projects: [] }) : json({ boards: [{ id: 'group_7', name: 'Committee' }] }) } = {}) {
  const dom = new JSDOM(await readFile(new URL(`${file}.html`, root), 'utf8'), { url: `https://extension.example/popup.html${captureId === null ? '' : `?capture=${captureId}`}` });
  globalThis.document = dom.window.document;
  globalThis.location = dom.window.location;
  globalThis.Option = dom.window.Option;
  globalThis.addEventListener = dom.window.addEventListener.bind(dom.window);
  globalThis.FileReader = dom.window.FileReader;
  globalThis.pandataskPendingFixture = pending;
  const calls = [];
  const permissionRemovals = [];
  const browserCalls = { query: 0, script: 0 };
  globalThis.browser = {
    storage: { local: {
      get: async () => structuredClone(stored),
      set: async (value) => Object.assign(stored, structuredClone(value)),
      remove: async (keys) => { for (const key of keys) delete stored[key]; },
    } },
    permissions: { request: async () => !denied, remove: async (details) => { permissionRemovals.push(details); if (revokeFails) throw new Error('Permission removal unavailable'); return !revokeReturnsFalse; } },
    runtime: { sendMessage: async () => ({captureId: stagedId}), openOptionsPage: async () => {} },
    tabs: { query: async () => { browserCalls.query++; return [{ id: 4, title: 'Article', url: draft.sourceUrl }]; } },
    scripting: { executeScript: async () => {
      browserCalls.script++;
      if (restricted) throw new Error('Restricted page');
      return [{ result: selection }];
    } },
  };
  globalThis.fetch = async (url, options) => { calls.push({ url, options }); return request(url, options); };
  let source = await readFile(new URL(`${file}.js`, root), 'utf8');
  source = source.replace("'./common.js'", JSON.stringify(commonUrl)).replace("'./capture-model.js'", JSON.stringify(modelUrl)).replace("'./context-capture.js'", JSON.stringify(contextUrl)).replace("'./destination-picker.js'", JSON.stringify(pickerUrl)).replace("'./quick-commands.js'", JSON.stringify(commandsUrl)).replace("'./note-capture.js'", JSON.stringify(noteCaptureUrl)).replace("'./note-composer.js'", JSON.stringify(noteComposerUrl));
  await import(`data:text/javascript;base64,${Buffer.from(`${source}\n// fixture ${++fixtureNumber}`).toString('base64')}`);
  const $ = (id) => dom.window.document.getElementById(id);
  const submit = (id) => $(id).dispatchEvent(new dom.window.Event('submit', { bubbles: true, cancelable: true }));
  const input = (id, value) => { $(id).value = value; $(id).dispatchEvent(new dom.window.Event('input', { bubbles: true })); };
  if (file === 'popup' && !$('note-mode').hidden && !$('capture-fields').disabled) await until(() => !$('note-reset').disabled);
  return { dom, $, stored, pending, calls, browserCalls, permissionRemovals, submit, input };
}

test('site validation allows WordPress subdirectories and local development, rejects unsafe URLs', () => {
  assert.equal(common.validateSettings({ ...settings, siteUrl: ' https://example.org/wordpress/// ' }).siteUrl, 'https://example.org/wordpress');
  assert.equal(common.validateSettings({ ...settings, siteUrl: 'http://localhost:8000/' }).siteUrl, 'http://localhost:8000');
  for (const url of ['http://example.org', 'https://user:pass@example.org', 'https://example.org/?key=x', 'https://example.org/#login', 'file:///tmp', 'not a url']) {
    assert.throws(() => common.validateSettings({ ...settings, siteUrl: url }));
  }
  assert.throws(() => common.validateSettings({ ...settings, username: 'a:b' }));
});

test('escaped HTML describes a quote safely and preserves Inbox and direct-board wire contracts', () => {
  const request = model.captureRequest(draft);
  assert.equal(request.path, '/users/me/inbox');
  assert.equal(request.body.description, '<p>Next &lt;step&gt; &amp; context</p><blockquote><p>&lt;script&gt;alert(1)&lt;/script&gt;<br>quote</p></blockquote>');
  assert.equal(request.body.source_url, draft.sourceUrl);
  const board = model.captureRequest({ ...draft, destination: 'group_7', includeUrl: false });
  assert.equal(board.path, '/boards/group_7/tasks');
  assert.equal(board.body.status, 'pending');
  assert.equal(board.body.attachment_url, undefined);
  assert.throws(() => model.captureRequest({ ...draft, title: '   ' }));
  assert.equal(model.pageUrl('about:config'), '');
});

test('draft context and expiration isolate accounts/pages and reuse only identical capture intents', () => {
  const saved = { ...draft, context: 'account/page', updatedAt: 100 };
  assert.equal(model.restoreDraft(saved, 'account/page', 200), saved);
  assert.equal(model.restoreDraft(saved, 'other/page', 200), null);
  assert.equal(model.restoreDraft(saved, 'account/page', 100 + model.DRAFT_TTL), null);
  const request = model.captureRequest(draft);
  const intent = model.captureIntent(null, request, 100);
  assert.equal(model.captureIntent(intent, request, 200), intent);
  assert.notEqual(model.captureIntent(intent, model.captureRequest({ ...draft, title: 'Changed' }), 200).key, intent.key);
  assert.notEqual(model.captureIntent(intent, request, 100 + model.DRAFT_TTL).key, intent.key);
});

test('API authenticates without cookies or redirects and refuses false success, HTTP errors and timeout', async () => {
  globalThis.fetch = async (url, options) => {
    assert.equal(url, 'https://tasks.example.org/wp-json/pandatask/v1/users/me/inbox');
    assert.equal(options.credentials, 'omit');
    assert.equal(options.redirect, 'error');
    assert.equal(options.headers['Idempotency-Key'], 'retry-key');
    assert.equal(Buffer.from(options.headers.Authorization.slice(6), 'base64').toString(), 'łuke:demopassword');
    return json({ task: { id: 17 } });
  };
  await common.apiRequest(settings, '/users/me/inbox', { method: 'POST', body: { name: 'Read' }, idempotencyKey: 'retry-key' });
  globalThis.fetch = async () => new Response('<html>Login</html>');
  await assert.rejects(common.apiRequest(settings, '/users/me/boards'), /did not return JSON/);
  globalThis.fetch = async () => json({ message: 'bad password' }, 401);
  await assert.rejects(common.apiRequest(settings, '/users/me/boards'), /Sign-in failed/);
  globalThis.fetch = async (url, options) => new Promise((resolve, reject) => options.signal.addEventListener('abort', () => reject(new DOMException('Abort', 'AbortError'))));
  await assert.rejects(common.apiRequest(settings, '/users/me/boards', { timeoutMs: 5 }), /timed out/);
  assert.throws(() => common.writableBoards({}), /writable-board list/);
  assert.throws(() => model.captureReceipt({}, settings.siteUrl), /did not confirm/);
  assert.equal(model.captureReceipt({ task: { id: 5, frontend_url: 'https://evil.example/' } }, settings.siteUrl).url, '');
});

test('browser facade handles both Firefox promises and Chromium callback errors', async () => {
  globalThis.browser = { tabs: { query: async () => [1] } };
  assert.deepEqual(await common.browserCall('tabs', 'query', {}), [1]);
  delete globalThis.browser;
  globalThis.chrome = { runtime: {}, tabs: { query: (query, callback) => callback([2]) } };
  assert.deepEqual(await common.browserCall('tabs', 'query', {}), [2]);
  globalThis.chrome.tabs.query = (query, callback) => {
    globalThis.chrome.runtime.lastError = { message: 'Tab unavailable' };
    callback();
    delete globalThis.chrome.runtime.lastError;
  };
  await assert.rejects(common.browserCall('tabs', 'query', {}), /Tab unavailable/);
  await assert.rejects(common.requestSitePermission(settings.siteUrl), /does not expose/);
  delete globalThis.chrome;
});

test('restricted selection still loads boards; repeated submits create once and reopening shows the receipt', async () => {
  const stored = { pandataskSettings: settings };
  const request = (url) => url.endsWith('/users/me/boards') ? json({ boards: [{ id: 'group_7', name: 'Committee' }] }) : json({ task: { id: 42, name: 'Stored task title', frontend_url: `${settings.siteUrl}/tasks/?open_task=42` } }, 201);
  const first = await ui('popup', { stored, restricted: true, request });
  assert.equal(first.$('capture-fields').disabled, false);
  assert.match(first.$('page-warning').textContent, /blocks text selection/);
  assert.equal(first.$('destination').options.length, 2);
  first.input('note', 'Keep this draft');
  await until(() => stored.pandataskDraft?.note === 'Keep this draft');
  first.submit('capture-form'); first.submit('capture-form');
  await until(() => stored.pandataskDraft?.receipt?.id === 42);
  assert.equal(first.calls.filter(({ options }) => options.method === 'POST').length, 1);
  assert.equal(first.$('success').hidden, false);
  assert.match(first.$('receipt').textContent, /Stored task title/);
  first.dom.window.close();
  const reopened = await ui('popup', { stored, request });
  assert.equal(reopened.$('success').hidden, false);
  assert.match(reopened.$('receipt').textContent, /Task #42/);
  assert.equal(reopened.calls.length, 1);
  reopened.dom.window.close();
});

test('an uncertain response keeps the draft and reuses its key on manual retry', async () => {
  let attempt = 0;
  const fixture = await ui('popup', { stored: { pandataskSettings: settings }, request: (url) => {
    if (url.endsWith('/users/me/boards')) return json({ boards: [] });
    return ++attempt === 1 ? new Response('proxy failed', { status: 502 }) : json({ task: { id: 56 } }, 201);
  } });
  fixture.submit('capture-form');
  await until(() => fixture.$('status').classList.contains('error'));
  assert.equal(fixture.$('success').hidden, true);
  assert.ok(fixture.stored.pandataskDraft.intent.key);
  fixture.submit('capture-form');
  await until(() => fixture.stored.pandataskDraft.receipt?.id === 56);
  const keys = fixture.calls.filter(({ options }) => options.method === 'POST').map(({ options }) => options.headers['Idempotency-Key']);
  assert.equal(keys.length, 2);
  assert.equal(keys[0], keys[1]);
  fixture.dom.window.close();
});

test('setup permission denial preserves the working connection; forgetting clears credentials and draft', async () => {
  const stored = { pandataskSettings: settings, pandataskDraft: draft };
  const fixture = await ui('options', { stored, denied: true });
  fixture.input('site-url', 'https://another.example');
  fixture.submit('settings-form');
  await until(() => fixture.$('status').classList.contains('error'));
  assert.deepEqual(stored.pandataskSettings, settings);
  assert.equal(fixture.calls.length, 0);
  fixture.$('disconnect').click();
  await until(() => !stored.pandataskSettings);
  assert.equal(stored.pandataskDraft, undefined);
  fixture.dom.window.close();
});

test('malformed board responses leave capture disabled with actionable feedback', async () => {
  const fixture = await ui('popup', { stored: { pandataskSettings: settings }, request: () => json({}) });
  assert.equal(fixture.$('capture-fields').disabled, true);
  assert.match(fixture.$('status').textContent, /writable-board list/);
  assert.equal(fixture.$('retry').hidden, false);
  fixture.dom.window.close();
});

test('permission requests retain the user gesture and omit ports for Firefox match patterns', async () => {
  let requested;
  globalThis.browser = { permissions: { request: (details) => { requested = details; return Promise.resolve(true); } } };
  const pending = common.requestSitePermission('http://localhost:8123/wordpress');
  assert.deepEqual(requested, { origins: ['http://localhost/*'] });
  assert.equal(await pending, true);
});

test('expired stored drafts are cleared and no longer override the current page', async () => {
  const stored = { pandataskSettings: settings, pandataskDraft: { ...draft, context: JSON.stringify([settings.siteUrl, settings.username, draft.sourceUrl]), updatedAt: Date.now() - model.DRAFT_TTL - 1 } };
  const fixture = await ui('popup', { stored });
  assert.equal(stored.pandataskDraft, undefined);
  assert.equal(fixture.$('note').value, '');
  assert.notEqual(fixture.$('title').value, draft.title);
  fixture.dom.window.close();
});

test('settings saves only after a valid board response and drops drafts when changing accounts', async () => {
  const stored = { pandataskSettings: settings, pandataskDraft: draft };
  const fixture = await ui('options', { stored });
  fixture.input('username', 'another-user');
  fixture.submit('settings-form');
  await until(() => stored.pandataskSettings.username === 'another-user');
  assert.equal(stored.pandataskDraft, undefined);
  assert.match(fixture.$('status').textContent, /Connected and saved/);
  fixture.dom.window.close();
});

test('task and note right-click actions both preserve the selected passage and original source', () => {
  const info = { menuItemId: contextModel.MENU_IDS.selection, pageUrl: 'https://example.org/original', frameUrl: 'https://frames.example.org/', selectionText: 'A quoted line\nAnother line' };
  const capture = contextModel.createContextCapture(info, { title: 'Original page', url: 'https://example.org/tab' });
  assert.equal(capture.record.sourceUrl, info.pageUrl);
  assert.equal(capture.record.sourceTitle, 'Original page');
  assert.equal(capture.record.selectedText, info.selectionText);
  const page = contextModel.createContextCapture({ ...info, menuItemId: contextModel.MENU_IDS.page }, { title: 'Original page' });
  assert.equal(page.record.selectedText, info.selectionText);
  const long = contextModel.createContextCapture({ ...info, selectionText: 'x'.repeat(20001) }, {});
  assert.equal(long.record.selectedText.length, 20000);
  assert.equal(long.record.selectionTruncated, true);
  assert.equal(contextModel.createContextCapture({ menuItemId: 'unknown' }, {}), null);
});

for (const platform of ['Firefox', 'Chromium']) test(`${platform} opens capture synchronously, waits for storage and never navigates or posts`, async () => {
  const stored = { pandataskDraft: { title: 'Keep my toolbar draft' } };
  const listeners = {}, menus = [], opened = [], badges = [];
  let releaseWrite, gateWrite = false, declinePopup = false;
  const local = {
    get: async () => structuredClone(stored),
    set: async (value) => {
      if (gateWrite) await new Promise((resolve) => { releaseWrite = resolve; });
      Object.assign(stored, structuredClone(value));
    },
    remove: async (keys) => { for (const key of keys) delete stored[key]; },
  };
  globalThis.browser = {
    storage: { local },
    runtime: { id: 'fixture', getURL: (path) => `moz-extension://fixture/${path}`,
      onInstalled: { addListener: (listener) => { listeners.install = listener; } },
      onStartup: { addListener: (listener) => { listeners.startup = listener; } },
      onMessage: { addListener: (listener) => { listeners.message = listener; } },
    },
    contextMenus: {
      removeAll: async () => { menus.length = 0; },
      create: (item, done) => { menus.push(item); done?.(); return item.id; },
      onClicked: { addListener: (listener) => { listeners.click = listener; } },
    },
    action: {
      openPopup: async (options) => { opened.push(options); if (declinePopup) throw new Error('Popup unavailable'); },
      setBadgeText: async (badge) => { badges.push(badge); },
      setTitle: async () => {},
    },
    tabs: { create: () => assert.fail('Context capture must stay on the original tab') },
  };
  globalThis.fetch = () => assert.fail('A menu click must not send a server request');
  if (platform === 'Chromium') {
    globalThis.chrome = globalThis.browser;
    delete globalThis.browser;
    const callbackApi = (area, method) => {
      const original = area[method];
      area[method] = (...args) => {
        const done = args.pop();
        void original(...args).then(done, (error) => {
          globalThis.chrome.runtime.lastError = { message: error.message }; done(); delete globalThis.chrome.runtime.lastError;
        });
      };
    };
    for (const method of ['get', 'set', 'remove']) callbackApi(local, method);
    callbackApi(globalThis.chrome.contextMenus, 'removeAll');
    for (const method of ['openPopup', 'setBadgeText', 'setTitle']) callbackApi(globalThis.chrome.action, method);
  }
  const source = (await readFile(new URL('background.js', root), 'utf8')).replace("'./common.js'", JSON.stringify(commonUrl)).replace("'./context-capture.js'", JSON.stringify(contextUrl));
  await import(`data:text/javascript;base64,${Buffer.from(`${source}\n// ${platform} popup`).toString('base64')}`);
  assert.equal(typeof listeners.click, 'function');
  await listeners.install();
  assert.equal(menus.length, 2);
  assert.equal(menus[0].title, 'Create a Pandatask task…');
  assert.ok(['page', 'selection', 'link', 'image', 'frame'].every((context) => menus[0].contexts.includes(context)));
  assert.equal(menus[1].id, contextModel.MENU_IDS.note);
  assert.ok(['page', 'selection', 'link', 'image', 'frame'].every((context) => menus[1].contexts.includes(context)));
  await listeners.startup(); assert.equal(menus.length, 2);
  const ids = [];
  for (const menuItemId of Object.values(contextModel.MENU_IDS)) {
    gateWrite = true;
    const count = opened.length;
    const work = listeners.click({ menuItemId, pageUrl: 'https://example.org/original', selectionText: 'Exact selected words' }, { id: 4, windowId: 2, title: 'Original page' });
    assert.equal(opened.length, count + 1, 'Popup must open in the original user gesture before storage resolves');
    let answer;
    const response = new Promise((resolve) => {
      assert.equal(listeners.message({ type: 'pandatask.captureContext', tabId: 4, sourceUrl: 'https://example.org/original' }, { id: 'fixture', url: 'moz-extension://fixture/popup.html' }, (value) => { answer = value; resolve(value); }), true);
    });
    assert.equal(answer, undefined, 'The handoff must wait for storage');
    await until(() => typeof releaseWrite === 'function');
    releaseWrite(); releaseWrite = null; gateWrite = false;
    await work;
    const result = await response;
    ids.push(result.captureId);
    const capture = await contextModel.loadContextCapture(result.captureId);
    assert.equal(capture.record.selectedText, 'Exact selected words');
    assert.equal(capture.record.captureKind, menuItemId === contextModel.MENU_IDS.note ? 'note' : 'task');
  }
  assert.notEqual(ids[0], ids[1]);
  assert.equal(await contextModel.loadTabCapture(4, 'https://example.org/another'), null);
  assert.equal(listeners.message({type: 'pandatask.captureContext', tabId: 4}, {id:'fixture',url:'https://example.org/'}, () => assert.fail('Page must not receive the selection')), false);
  declinePopup = true;
  await listeners.click({menuItemId: contextModel.MENU_IDS.selection, pageUrl:'https://example.org/original', selectionText:'Kept even if auto-open fails'}, {id:4});
  assert.equal(badges.at(-1).text, '1');
  const kept = await contextModel.loadTabCapture(4, 'https://example.org/original');
  assert.equal((await contextModel.loadContextCapture(kept)).record.selectedText, 'Kept even if auto-open fails');
  assert.equal(stored.pandataskDraft.title, 'Keep my toolbar draft');
});

test('right-click review uses the saved selection and preserves toolbar draft through capture and reload', async () => {
  const capture = contextModel.createContextCapture({ menuItemId: contextModel.MENU_IDS.selection, pageUrl: 'https://example.org/original', selectionText: 'A quoted line\nAnother line' }, { title: 'Original page' });
  const toolbarDraft = { ...draft, note: 'Keep this toolbar note' };
  const stored = { pandataskSettings: settings, pandataskDraft: toolbarDraft, [capture.key]: capture.record };
  const request = (url, options) => {
    if (options.method !== 'POST') return json({ boards: [] });
    const body = JSON.parse(options.body);
    assert.equal(body.source_url, capture.record.sourceUrl);
    assert.equal(body.description, '<blockquote><p>A quoted line<br>Another line</p></blockquote>');
    return json({ task: { id: 89, name: body.name } }, 201);
  };
  const review = await ui('popup', { stored, captureId: capture.id, request });
  assert.equal(review.$('title').value, 'A quoted line');
  assert.deepEqual(review.browserCalls, { query: 0, script: 0 });
  assert.equal(review.dom.window.document.querySelector('h1').textContent, 'Create a task');
  assert.equal(review.$('capture-kind').hidden, true);
  assert.equal(review.calls.length, 1);
  review.submit('capture-form');
  await until(() => stored[capture.key].draft?.receipt?.id === 89);
  assert.deepEqual(stored.pandataskDraft, toolbarDraft);
  const key = stored[capture.key].draft.intent.key;
  review.dom.window.close();
  const reopened = await ui('popup', { stored, captureId: capture.id, request });
  assert.equal(reopened.$('success').hidden, false);
  assert.equal(stored[capture.key].draft.intent.key, key);
  assert.equal(reopened.calls.length, 1);
  reopened.$('another').click();
  await until(() => reopened.$('success').hidden);
  assert.equal(stored[capture.key].selectedText, capture.record.selectedText);
  assert.equal(reopened.$('title').value, 'A quoted line');
  reopened.dom.window.close();
});

const noteApi = (url, options) => {
  if (url.endsWith('/users/me/boards')) return json({ boards: [{ id: 'user_8', name: 'Private tasks' }, { id: 'group_7', name: 'Committee' }] });
  if (url.includes('/projects')) return json({ projects: [{ id: 11, name: 'Article research', board_name: 'group_7' }] });
  if (url.includes('/categories')) return json({ categories: [{ id: 14, name: 'Research' }] });
  if (url.includes('/users/me/tasks')) return json({ tasks: [{ id: 21, name: 'Write the article' }] });
  if (options.method === 'POST' && url.endsWith('/notes')) {
    const body = JSON.parse(options.body);
    return json({ persisted: true, note: { ...body, id: 91, version: 1, title: body.title || body.content.split('\n')[0] || 'Source note', frontend_url: `${settings.siteUrl}/tasks?open_note=91` } }, 201);
  }
  assert.fail(`Unexpected note fixture request: ${url}`);
};

for (const [scenario, selectionText, referenceUrl] of [
  ['selected passage', 'A passage worth keeping.\nA second line.', ''],
  ['whole page', '', ''],
  ['clicked link', '', 'https://example.org/linked'],
  ['clicked image', '', 'https://example.org/image.png'],
]) test(`right-click Note for ${scenario} separates context from captured source material`, async () => {
  const capture = contextModel.createContextCapture({ menuItemId: contextModel.MENU_IDS.note, pageUrl: draft.sourceUrl, selectionText, linkUrl: referenceUrl }, { id: 4, windowId: 2, title: 'Original page' });
  const stored = { pandataskSettings: settings, [capture.key]: capture.record, [contextModel.tabCaptureKey(4)]: { id: capture.id, sourceUrl: draft.sourceUrl } };
  const pending = new Map();
  const fixture = await ui('popup', { stored, pending, captureId: capture.id, request: noteApi });
  assert.equal(fixture.$('capture-kind').hidden, true);
  assert.equal(fixture.$('capture-heading').textContent, 'Keep a note');
  assert.equal(fixture.$('capture-form').hidden, true);
  assert.equal(fixture.$('note-content').value, '');
  assert.equal(fixture.$('note-selection').hidden, !selectionText);
  assert.equal(fixture.$('note-selected-text').value, selectionText);
  assert.equal(fixture.$('note-selected-text').readOnly, true);
  assert.equal(fixture.$('note-title').type, 'hidden');
  assert.equal(fixture.$('note-instructions').type, 'hidden');
  assert.equal(fixture.$('note-audience').textContent, 'Only me');
  assert.equal(fixture.$('note-command-panel').hidden, true);
  if (selectionText) assert.match(fixture.$('note-selection-status').textContent, /saved with its source, separately/);
  const content = 'My own observation about the source.';
  fixture.input('note-content', content);
  key(fixture, 'note-content', 'Enter', { ctrlKey: true });
  await until(() => !fixture.$('note-success').hidden);
  const posted = fixture.calls.filter(({ options }) => options.method === 'POST');
  assert.equal(posted.length, 1);
  const body = JSON.parse(posted[0].options.body);
  assert.equal(body.content, content);
  assert.equal(body.content_format, 'plain');
  assert.equal(body.scope, 'private');
  assert.equal(body.sources[0].url, draft.sourceUrl);
  assert.equal(body.sources[0].excerpt, selectionText);
  assert.equal(body.sources.length, referenceUrl ? 2 : 1);
  if (referenceUrl) assert.equal(body.sources[1].url, referenceUrl);
  assert.equal(pending.size, 0);
  assert.equal(stored[capture.key].noteReceipt.id, 91);
  assert.equal(await contextModel.loadTabCapture(4, draft.sourceUrl), null);
  fixture.dom.window.close();
  const reopened = await ui('popup', { stored, pending, captureId: capture.id, request: noteApi });
  assert.equal(reopened.$('note-form').hidden, true);
  assert.equal(reopened.$('note-success').hidden, false);
  assert.match(reopened.$('note-receipt').textContent, /Note #91/);
  assert.equal(reopened.calls.filter(({ options }) => options.method === 'POST').length, 0);
  reopened.dom.window.close();
});

test('toolbar Note uses the current selection while preserving an older task draft', async () => {
  const context = JSON.stringify([settings.siteUrl, settings.username, draft.sourceUrl]);
  const stored = { pandataskSettings: settings, pandataskDraft: { ...draft, selectedText: 'Old task quote', context, updatedAt: Date.now() } };
  const fixture = await ui('popup', { stored, request: noteApi });
  assert.equal(fixture.$('capture-kind').hidden, false);
  assert.equal(fixture.$('selection-preview').textContent, 'Old task quote');
  fixture.$('capture-note-mode').click();
  await until(() => !fixture.$('note-save').disabled && !fixture.$('note-mode').hidden);
  assert.equal(fixture.$('note-content').value, '');
  assert.equal(fixture.$('note-selected-text').value, draft.selectedText);
  assert.equal(stored.pandataskDraft.selectedText, 'Old task quote');
  fixture.input('note-content', 'A different idea for a note');
  fixture.$('capture-task-mode').click();
  await until(() => fixture.$('note-mode').hidden);
  assert.equal(fixture.$('note').value, draft.note);
  fixture.$('capture-note-mode').click();
  await until(() => !fixture.$('note-mode').hidden);
  assert.equal(fixture.$('note-content').value, 'A different idea for a note');
  fixture.dom.window.close();
});

test('a selected passage can be saved with empty context and without links', async () => {
  const capture = contextModel.createContextCapture({ menuItemId: contextModel.MENU_IDS.note, pageUrl: draft.sourceUrl, selectionText: 'Only the selected passage.' }, { id: 4, title: 'Original source' });
  const fixture = await ui('popup', { stored: { pandataskSettings: settings, [capture.key]: capture.record }, captureId: capture.id, request: noteApi });
  fixture.$('note-include-url').checked = false;
  fixture.$('note-include-url').dispatchEvent(new fixture.dom.window.Event('input', { bubbles: true }));
  key(fixture, 'note-content', 'Enter', { ctrlKey: true });
  await until(() => !fixture.$('note-success').hidden);
  const body = JSON.parse(fixture.calls.find(({ options }) => options.method === 'POST').options.body);
  assert.equal(body.content, '');
  assert.equal(body.sources[0].excerpt, capture.record.selectedText);
  assert.equal(body.sources[0].kind, 'manual');
  assert.match(body.sources[0].external_id, /:selection$/);
  fixture.dom.window.close();
});

test('omitting the selected passage is explicit and preserves user context and links', async () => {
  const capture = contextModel.createContextCapture({ menuItemId: contextModel.MENU_IDS.note, pageUrl: draft.sourceUrl, selectionText: 'Passage to omit.' }, { id: 4, title: 'Original source' });
  const fixture = await ui('popup', { stored: { pandataskSettings: settings, [capture.key]: capture.record }, captureId: capture.id, request: noteApi });
  fixture.input('note-content', 'My own context.');
  fixture.$('note-include-selection').checked = false;
  fixture.$('note-include-selection').dispatchEvent(new fixture.dom.window.Event('input', { bubbles: true }));
  assert.match(fixture.$('note-selection-status').textContent, /passage will not be saved/);
  key(fixture, 'note-content', 'Enter', { ctrlKey: true });
  await until(() => !fixture.$('note-success').hidden);
  const body = JSON.parse(fixture.calls.find(({ options }) => options.method === 'POST').options.body);
  assert.equal(body.content, 'My own context.');
  assert.equal(body.sources[0].excerpt, '');
  assert.equal(body.sources[0].url, draft.sourceUrl);
  fixture.dom.window.close();
});

test('Note commands produce removable context chips, keep references private and store AI instructions separately', async () => {
  const fixture = await ui('popup', { stored: { pandataskSettings: settings }, request: noteApi });
  fixture.$('capture-note-mode').click();
  await until(() => !fixture.$('note-save').disabled && !fixture.$('note-mode').hidden);
  fixture.input('note-content', 'Keep this material ');
  await openCommand(fixture, '/sp Article', 'note-content');
  key(fixture, 'note-command-query', 'Enter');
  await until(() => fixture.$('note-command-panel').hidden);
  assert.equal(fixture.$('note-project').value, '11');
  assert.match(fixture.$('note-context-chips').textContent, /Article research/);
  assert.equal(fixture.$('note-board').value, 'private');
  await openCommand(fixture, '/ai Connect this with my article', 'note-content');
  key(fixture, 'note-command-query', 'Enter');
  await until(() => fixture.$('note-command-panel').hidden);
  assert.equal(fixture.$('note-instructions').value, 'Connect this with my article');
  assert.equal(fixture.$('note-content').value, 'Keep this material ');
  assert.match(fixture.$('note-context-chips').textContent, /AI instructions/);
  fixture.$('note-audience').click();
  await until(() => fixture.$('note-command-options').children.length > 0);
  fixture.input('note-command-query', 'Committee');
  await until(() => fixture.$('note-command-options').children[0]?.textContent === 'Committee');
  key(fixture, 'note-command-query', 'Enter');
  await until(() => fixture.$('note-command-panel').hidden);
  assert.equal(fixture.$('note-board').value, 'group_7');
  assert.equal(fixture.$('note-audience').textContent, 'Committee');
  assert.equal(fixture.$('note-project').value, '11');
  const remove = [...fixture.$('note-context-chips').querySelectorAll('button')].find((button) => button.getAttribute('aria-label').includes('Project:'));
  remove.click();
  assert.equal(fixture.$('note-project').value, '');
  assert.equal(fixture.$('note-board').value, 'group_7');
  fixture.$('note-details-command').click();
  fixture.input('note-command-query', '/sb');
  key(fixture, 'note-command-query', 'Escape');
  assert.equal(fixture.$('note-content').value, 'Keep this material ');
  key(fixture, 'note-content', 'Enter', { ctrlKey: true });
  await until(() => !fixture.$('note-success').hidden);
  const body = JSON.parse(fixture.calls.find(({ options }) => options.method === 'POST').options.body);
  assert.equal(body.instructions, 'Connect this with my article');
  assert.equal(body.content, 'Keep this material ');
  assert.equal(body.board_name, 'group_7');
  assert.deepEqual(body.references, []);
  fixture.dom.window.close();
});

test('uncertain Note save keeps its body and exact retry identity across popup reopening', async () => {
  const capture = contextModel.createContextCapture({ menuItemId: contextModel.MENU_IDS.note, pageUrl: draft.sourceUrl, selectionText: 'Original passage' }, { id: 4, title: 'Original source' });
  const stored = { pandataskSettings: settings, [capture.key]: capture.record }, pending = new Map();
  let attempts = 0;
  const request = (url, options) => options.method === 'POST' && ++attempts === 1 ? json({ message: 'Reply lost' }, 502) : noteApi(url, options);
  let fixture = await ui('popup', { stored, pending, captureId: capture.id, request });
  fixture.input('note-content', 'Edited passage with my observation');
  fixture.submit('note-form');
  await until(() => fixture.$('note-save').textContent === 'Retry note capture' && !fixture.$('note-save').disabled);
  const firstRequest = fixture.calls.find(({ options }) => options.method === 'POST').options.body;
  assert.equal(fixture.$('note-fields').disabled, true);
  assert.equal(stored[capture.key].completedAt, undefined);
  fixture.dom.window.close();
  fixture = await ui('popup', { stored, pending, captureId: capture.id, request });
  assert.equal(fixture.$('note-content').value, 'Edited passage with my observation');
  assert.equal(fixture.$('note-save').textContent, 'Retry note capture');
  fixture.submit('note-form');
  await until(() => !fixture.$('note-success').hidden);
  assert.equal(fixture.calls.find(({ options }) => options.method === 'POST').options.body, firstRequest);
  assert.equal(pending.size, 0);
  fixture.dom.window.close();
});

test('completing an older menu capture preserves a newer capture staged for the same tab', async () => {
  const old = contextModel.createContextCapture({ menuItemId: contextModel.MENU_IDS.note, pageUrl: draft.sourceUrl }, { id: 4 });
  const latest = contextModel.createContextCapture({ menuItemId: contextModel.MENU_IDS.page, pageUrl: draft.sourceUrl }, { id: 4 });
  const stored = { [old.key]: old.record, [latest.key]: latest.record, [contextModel.tabCaptureKey(4)]: { id: latest.id, sourceUrl: draft.sourceUrl } };
  const fixture = await ui('popup', { stored });
  await contextModel.completeContextCapture(old.id);
  assert.equal(await contextModel.loadTabCapture(4, draft.sourceUrl), latest.id);
  assert.equal(stored[latest.key].completedAt, undefined);
  fixture.dom.window.close();
});

test('task captures a clicked reference as its link and retains the originating page in context', () => {
  const request = model.captureRequest({ ...draft, referenceUrl: 'https://example.org/linked?x=1&y=2' });
  assert.equal(request.body.source_url, 'https://example.org/linked?x=1&y=2');
  assert.match(request.body.description, /Source page: <a href="https:\/\/example.org\/article">Article<\/a>/);
  const withoutLinks = model.captureRequest({ ...draft, referenceUrl: 'https://example.org/linked', includeUrl: false });
  assert.equal(withoutLinks.body.source_url, undefined);
  assert.equal(withoutLinks.body.description.includes('Source page:'), false);
});

test('expired or invalid context links fail closed and cleanup never removes settings or fresh captures', async () => {
  const old = contextModel.createContextCapture({ menuItemId: contextModel.MENU_IDS.page }, {}, Date.now() - model.DRAFT_TTL - 1);
  const fresh = contextModel.createContextCapture({ menuItemId: contextModel.MENU_IDS.page }, {});
  const stored = { pandataskSettings: settings, [old.key]: old.record, [fresh.key]: fresh.record };
  const expiredReview = await ui('popup', { stored, captureId: old.id });
  assert.match(expiredReview.$('page-warning').textContent, /expired/);
  assert.equal(expiredReview.$('capture-fields').disabled, true);
  assert.equal(expiredReview.calls.length, 0);
  assert.equal(stored[old.key], undefined);
  assert.ok(stored[fresh.key]);
  await assert.rejects(contextModel.loadContextCapture('../pandataskSettings'), /Invalid capture link/);
  await contextModel.clearContextCaptures();
  assert.equal(stored[fresh.key], undefined);
  assert.deepEqual(stored.pandataskSettings, settings);
  expiredReview.dom.window.close();
});

test('first connection retains right-click source while forgetting removes all context captures', async () => {
  const capture = contextModel.createContextCapture({ menuItemId: contextModel.MENU_IDS.selection, pageUrl: draft.sourceUrl, selectionText: 'Keep this quote' }, { title: 'Article' });
  const stored = { [capture.key]: capture.record };
  const fixture = await ui('options', { stored });
  fixture.input('site-url', settings.siteUrl);
  fixture.input('username', settings.username);
  fixture.input('app-password', settings.appPassword);
  fixture.submit('settings-form');
  await until(() => stored.pandataskSettings);
  assert.equal(stored[capture.key].selectedText, 'Keep this quote');
  fixture.$('disconnect').click();
  await until(() => !stored.pandataskSettings);
  assert.equal(stored[capture.key], undefined);
  fixture.dom.window.close();
});

test('task details use existing deadline/priority/project contracts and retain legacy default retry fingerprints', () => {
  const board = model.captureRequest({ ...draft, destination: 'group_7', deadline: '2027-09-15', priority: 8, projectId: '30' });
  assert.equal(board.body.deadline, '2027-09-15');
  assert.equal(board.body.priority, 8);
  assert.equal(board.body.project_id, 30);
  assert.equal(model.captureRequest({ ...draft, priority: 10 }).body.priority, 10);
  assert.equal(model.captureRequest({ ...draft, priority: 5, deadline: '', projectId: '' }).body.priority, undefined);
  for (const fields of [{deadline:'2027-02-30'}, {deadline:'1800-01-01'}, {deadline:'2201-01-01'}, {priority:0}, {priority:11}, {priority:'8'}, {projectId:'wrong'}]) {
    assert.throws(() => model.captureRequest({ ...draft, destination:'group_7', ...fields }));
  }
  assert.throws(() => model.captureRequest({ ...draft, deadline:'2027-09-15' }), /Choose a board/);
  assert.throws(() => model.captureRequest({ ...draft, projectId:'30' }), /Choose a board/);
  const initial = model.captureRequest(draft);
  const explicitDefaults = model.captureRequest({...draft, priority:5, deadline:'', projectId:''});
  assert.deepEqual(initial, explicitDefaults);
  const intent = model.captureIntent(null, board);
  assert.notEqual(model.captureIntent(intent, model.captureRequest({...draft,destination:'group_7',priority:8,deadline:'2027-09-16',projectId:'30'})).key,intent.key);
});

const choose = (fixture, field, text) => {
  fixture.$(field).focus();
  fixture.input(field, text);
  fixture.$(field).dispatchEvent(new fixture.dom.window.KeyboardEvent('keydown', {key:'ArrowDown',bubbles:true}));
  fixture.$(field).dispatchEvent(new fixture.dom.window.KeyboardEvent('keydown', {key:'Enter',bubbles:true}));
};

test('searchable boards and hierarchical projects capture and restore all task details without cross-board projects', async () => {
  const stored = {pandataskSettings: settings};
  let posts = 0;
  const request = (url, options) => {
    if (url.endsWith('/users/me/boards')) return json({boards:[{id:'group_7',name:'Events Team'}]});
    if (url.includes('/projects')) {
      assert.ok(url.endsWith('/boards/group_7/projects?private_only=true'));
      return json({projects:[{id:29,name:'Programme',parent_project_id:null,board_name:'group_7'}, {id:30,name:'Spring campaign',parent_project_id:29,board_name:'group_7'}, {id:31,name:'Foreign project',board_name:'group_9'}]});
    }
    assert.equal(options.method,'POST'); posts++;
    const body=JSON.parse(options.body);
    assert.equal(body.deadline,'2027-09-15'); assert.equal(body.priority,8); assert.equal(body.project_id,30);
    return json({task:{id:90,name:body.name}},201);
  };
  const fixture = await ui('popup',{stored,request});
  assert.equal(fixture.$('task-details').open,false);
  choose(fixture,'destination-search','Events');
  await until(() => !fixture.$('project-search').disabled);
  assert.equal(fixture.$('destination').value,'group_7');
  fixture.$('project-search').focus();
  assert.ok(fixture.$('project-options').textContent.includes('Programme › Spring campaign'));
  assert.ok(!fixture.$('project-options').textContent.includes('Foreign'));
  choose(fixture,'project-search','Spring');
  fixture.input('deadline','2027-09-15'); fixture.input('priority','8');
  await until(() => stored.pandataskDraft?.projectId==='30' && stored.pandataskDraft?.deadline==='2027-09-15');
  fixture.dom.window.close();
  const reopened=await ui('popup',{stored,request});
  assert.equal(reopened.$('project-search').value,'Programme › Spring campaign');
  assert.equal(reopened.$('deadline').value,'2027-09-15');
  assert.equal(reopened.$('priority').value,'8');
  assert.equal(reopened.$('task-details').open,true);
  reopened.submit('capture-form');
  await until(() => stored.pandataskDraft?.receipt?.id===90);
  assert.equal(posts,1);
  reopened.dom.window.close();
});

test('native popup handoff restores the clicked quote without scripting or overwriting toolbar drafts', async () => {
  const capture=contextModel.createContextCapture({menuItemId:contextModel.MENU_IDS.selection,pageUrl:draft.sourceUrl,selectionText:'Exact clicked quote'}, {title:'Original page'});
  const stored={pandataskSettings:settings,pandataskDraft:{...draft,note:'Other toolbar draft'},[capture.key]:capture.record};
  const fixture=await ui('popup',{stored,stagedId:capture.id});
  assert.deepEqual(fixture.browserCalls,{query:1,script:0});
  assert.equal(fixture.$('title').value,'Exact clicked quote');
  fixture.input('note','My review note');
  await until(() => stored[capture.key].draft?.note==='My review note');
  assert.equal(stored.pandataskDraft.note,'Other toolbar draft');
  fixture.dom.window.close();
});

test('late project responses do not restore another board and Inbox never drops an entered deadline', async () => {
  let finish;
  const stored={pandataskSettings:settings};
  const fixture=await ui('popup',{stored,request:(url) => {
    if(url.endsWith('/users/me/boards')) return json({boards:[{id:'group_7',name:'Committee'}]});
    if(url.includes('/projects')) return new Promise((resolve)=>{finish=resolve;});
    assert.fail('Invalid Inbox details must not be posted');
  }});
  choose(fixture,'destination-search','Committee');
  fixture.input('deadline','2027-09-15');
  choose(fixture,'destination-search','Inbox');
  finish(json({projects:[{id:30,name:'Late project',board_name:'group_7'}]}));
  await until(() => stored.pandataskDraft?.destination==='inbox');
  assert.equal(fixture.$('project-section').hidden,true);
  assert.equal(fixture.$('deadline').value,'2027-09-15');
  fixture.submit('capture-form');
  await until(() => fixture.$('status').textContent.includes('Choose a board'));
  assert.equal(fixture.calls.filter((call)=>call.options.method==='POST').length,0);
  assert.equal(fixture.$('deadline').value,'2027-09-15');
  fixture.dom.window.close();
});

test('a missing restored project requires an explicit replacement, and clearing connection removes tab pointers', async () => {
  const context=JSON.stringify([settings.siteUrl,settings.username,draft.sourceUrl]);
  const stored={pandataskSettings:settings,pandataskDraft:{...draft,destination:'group_7',projectId:'99',context,updatedAt:Date.now()},pandataskContextTab4:'unrelated'};
  const request=(url)=>url.includes('/projects')?json({projects:[]}):json({boards:[{id:'group_7',name:'Committee'}]});
  let fixture=await ui('popup',{stored,request});
  assert.match(fixture.$('project-status').textContent,/no longer available/);
  fixture.input('note','Edited before replacing project');
  await until(()=>stored.pandataskDraft?.note==='Edited before replacing project');
  assert.equal(stored.pandataskDraft.projectId,'99');
  fixture.dom.window.close();
  fixture=await ui('popup',{stored,request});
  assert.match(fixture.$('project-status').textContent,/no longer available/);
  fixture.submit('capture-form');
  await until(()=>fixture.$('status').textContent.includes('Choose a project'));
  choose(fixture,'project-search','No project');
  fixture.input('note','Now explicitly unassigned');
  await until(()=>stored.pandataskDraft?.projectId==='');
  stored[contextModel.tabCaptureKey(4)]={id:'unused',sourceUrl:draft.sourceUrl};
  await contextModel.clearContextCaptures();
  assert.equal(stored[contextModel.tabCaptureKey(4)],undefined);
  assert.equal(stored.pandataskContextTab4,'unrelated');
  fixture.dom.window.close();
});

const key = (fixture, field, value, extra = {}) => {
  const event = new fixture.dom.window.KeyboardEvent('keydown', { key: value, bubbles: true, cancelable: true, ...extra });
  fixture.$(field).dispatchEvent(event);
  return event;
};
const openCommand = async (fixture, command, editor = 'title') => {
  const field = fixture.$(editor);
  if (field.value && !/\s$/.test(field.value)) fixture.input(editor, `${field.value} `);
  field.focus(); field.setSelectionRange(field.value.length, field.value.length);
  assert.equal(key(fixture, editor, '/').defaultPrevented, true);
  const prefix = editor === 'note-content' ? 'note-' : '';
  assert.equal(fixture.$(`${prefix}command-panel`).hidden, false);
  assert.equal(fixture.dom.window.document.activeElement, fixture.$(`${prefix}command-query`));
  fixture.input(`${prefix}command-query`, command);
  key(fixture, `${prefix}command-query`, 'Enter');
  await until(() => fixture.$(`${prefix}command-label`).textContent !== 'Quick command' && fixture.$(`${prefix}command-options`).children.length > 0);
};
const commandValue = async (fixture, query) => {
  fixture.input('command-query', query);
  await until(() => fixture.$('command-query').getAttribute('aria-activedescendant'));
  key(fixture, 'command-query', 'Enter');
};

test('priority commands return to the exact title caret and persist without submitting', async () => {
  const stored = { pandataskSettings: settings };
  const fixture = await ui('popup', { stored });
  fixture.input('title', 'Send the report after review');
  const title = fixture.$('title'); title.focus(); title.setSelectionRange(16, 16);
  key(fixture, 'title', '/');
  fixture.input('command-query', '/p high'); key(fixture, 'command-query', 'Enter');
  await until(() => fixture.$('command-options').textContent === 'High');
  key(fixture, 'command-query', 'Enter');
  await until(() => fixture.$('command-panel').hidden);
  assert.equal(title.value, 'Send the report after review');
  assert.equal(title.selectionStart, 16);
  assert.equal(fixture.dom.window.document.activeElement, title);
  assert.equal(fixture.$('priority').value, '8');
  assert.equal(stored.pandataskDraft.priority, 8);
  assert.equal(fixture.calls.filter((call) => call.options.method === 'POST').length, 0);
  fixture.dom.window.close();
});

test('project commands guide Inbox through board selection and preserve nested project IDs', async () => {
  const stored = { pandataskSettings: settings };
  const request = (url) => url.includes('/projects') ? json({ projects: [
    { id: 29, name: 'Programme', parent_project_id: null, board_name: 'group_7' },
    { id: 30, name: 'Spring campaign', parent_project_id: 29, board_name: 'group_7' },
    { id: 31, name: 'Foreign project', board_name: 'group_9' },
  ] }) : json({ boards: [{ id: 'group_7', name: 'Events Team' }] });
  const fixture = await ui('popup', { stored, request });
  fixture.input('note', 'Keep this context ');
  await openCommand(fixture, '/sp Spring', 'note');
  assert.equal(fixture.$('command-label').textContent, 'Choose board');
  assert.match(fixture.$('command-hint').textContent, /Choose a board first/);
  assert.ok(!fixture.$('command-options').textContent.includes('Inbox'));
  await commandValue(fixture, 'Events');
  await until(() => fixture.$('command-label').textContent === 'Choose project' && fixture.$('command-options').textContent.includes('Spring'));
  assert.equal(fixture.$('command-options').textContent, 'Programme › Spring campaign');
  key(fixture, 'command-query', 'Enter');
  await until(() => fixture.$('command-panel').hidden);
  assert.equal(fixture.$('destination').value, 'group_7');
  assert.equal(fixture.$('project').value, '30');
  assert.equal(fixture.$('note').value, 'Keep this context ');
  assert.equal(stored.pandataskDraft.projectId, '30');
  fixture.dom.window.close();
  const reopened = await ui('popup', { stored, request });
  assert.equal(reopened.$('project-search').value, 'Programme › Spring campaign');
  assert.equal(reopened.$('command-panel').hidden, true);
  reopened.dom.window.close();
});

test('deadline commands validate full dates, support relative choices and explicitly clear the date', async () => {
  const fixture = await ui('popup', { stored: { pandataskSettings: settings } });
  await openCommand(fixture, '/d');
  assert.equal(fixture.$('command-label').textContent, 'Choose due date');
  for (const invalid of ['2027-02-30', '1800-01-01', '2201-01-01']) {
    fixture.input('command-query', invalid);
    assert.equal(fixture.$('command-query').hasAttribute('aria-activedescendant'), false);
    key(fixture, 'command-query', 'Enter');
    assert.equal(fixture.$('deadline').value, '');
    assert.equal(fixture.$('command-panel').hidden, false);
  }
  await commandValue(fixture, '2028-02-29');
  await until(() => fixture.$('command-label').textContent === 'Choose board' && fixture.$('command-options').textContent.includes('Committee'));
  key(fixture, 'command-query', 'Enter');
  await until(() => fixture.$('command-panel').hidden);
  assert.equal(fixture.$('deadline').value, '2028-02-29');
  await openCommand(fixture, '/d tomorrow');
  await until(() => fixture.$('command-options').textContent.startsWith('Tomorrow'));
  const tomorrow = fixture.$('command-options').textContent.split(' · ')[1];
  key(fixture, 'command-query', 'Enter');
  await until(() => fixture.$('command-panel').hidden);
  assert.equal(fixture.$('deadline').value, tomorrow);
  await openCommand(fixture, '/d');
  await commandValue(fixture, 'No due date');
  await until(() => fixture.$('command-panel').hidden);
  assert.equal(fixture.$('deadline').value, '');
  fixture.dom.window.close();
});

test('board commands keep the current project when the board is unchanged; clearing a due date works in Inbox', async () => {
  const context = JSON.stringify([settings.siteUrl, settings.username, draft.sourceUrl]);
  const stored = { pandataskSettings: settings, pandataskDraft: { ...draft, destination: 'group_7', projectId: '30', context, updatedAt: Date.now() } };
  const request = (url) => url.includes('/projects') ? json({ projects: [{ id: 30, name: 'Spring campaign', board_name: 'group_7' }] }) : json({ boards: [{ id: 'group_7', name: 'Committee' }] });
  const fixture = await ui('popup', { stored, request });
  await openCommand(fixture, '/sb Committee');
  key(fixture, 'command-query', 'Enter');
  await until(() => fixture.$('command-panel').hidden);
  assert.equal(fixture.$('project').value, '30');
  await openCommand(fixture, '/sb Inbox');
  key(fixture, 'command-query', 'Enter');
  await until(() => fixture.$('command-panel').hidden);
  assert.equal(fixture.$('destination').value, 'inbox');
  fixture.input('deadline', '2027-09-15');
  await openCommand(fixture, '/d No due date');
  key(fixture, 'command-query', 'Enter');
  await until(() => fixture.$('command-panel').hidden);
  assert.equal(fixture.$('deadline').value, '');
  assert.equal(fixture.$('destination').value, 'inbox');
  fixture.dom.window.close();
});

test('Escape preserves literal commands, cancels value editors and leaves URLs, paste and composition alone', async () => {
  const fixture = await ui('popup', { stored: { pandataskSettings: settings } });
  fixture.input('title', 'Read https:');
  fixture.$('title').setSelectionRange(11, 11);
  assert.equal(key(fixture, 'title', '/').defaultPrevented, false);
  fixture.input('title', '/pasted/path');
  assert.equal(fixture.$('command-panel').hidden, true);
  fixture.input('title', 'Write '); fixture.$('title').setSelectionRange(6, 6);
  assert.equal(key(fixture, 'title', '/', { isComposing: true }).defaultPrevented, false);
  key(fixture, 'title', '/'); fixture.input('command-query', '/docs');
  key(fixture, 'command-query', 'Escape');
  assert.equal(fixture.$('title').value, 'Write /docs');
  assert.equal(fixture.dom.window.document.activeElement, fixture.$('title'));
  await openCommand(fixture, '/p');
  fixture.input('command-query', 'High');
  key(fixture, 'command-query', 'Escape');
  assert.equal(fixture.$('priority').value, '5');
  assert.equal(fixture.$('title').value, 'Write /docs ');
  await new Promise((resolve) => setTimeout(resolve, 0));
  fixture.dom.window.close();
});

test('commands never submit on Enter; explicit Ctrl/Cmd+Enter validates and captures only once', async () => {
  const stored = { pandataskSettings: settings };
  const request = (url, options) => options.method === 'POST' ? json({ task: { id: 117 } }, 201) : json({ boards: [] });
  const fixture = await ui('popup', { stored, request });
  await openCommand(fixture, '/p');
  key(fixture, 'command-query', 'Enter', { ctrlKey: true });
  fixture.submit('capture-form');
  assert.equal(fixture.calls.filter((call) => call.options.method === 'POST').length, 0);
  key(fixture, 'command-query', 'ArrowDown');
  key(fixture, 'command-query', 'Enter');
  await until(() => fixture.$('command-panel').hidden);
  fixture.input('title', ''); key(fixture, 'title', 'Enter', { ctrlKey: true });
  assert.equal(fixture.calls.filter((call) => call.options.method === 'POST').length, 0);
  fixture.input('title', 'Keyboard capture');
  key(fixture, 'title', 'Enter', { metaKey: true }); key(fixture, 'title', 'Enter', { metaKey: true });
  await until(() => stored.pandataskDraft?.receipt?.id === 117);
  assert.equal(fixture.calls.filter((call) => call.options.method === 'POST').length, 1);
  assert.equal(fixture.$('command-panel').hidden, true);
  fixture.$('another').click();
  await until(() => !fixture.$('capture-form').hidden);
  assert.equal(fixture.dom.window.document.activeElement, fixture.$('title'));
  assert.equal(fixture.$('priority').value, '5');
  assert.equal(fixture.$('destination').value, 'inbox');
  assert.equal(fixture.$('deadline').value, '');
  fixture.dom.window.close();
});


test('reopened rejected image capture enables repair and preserves accepted note and frame source', async () => {
  const capture = contextModel.createContextCapture({menuItemId:contextModel.MENU_IDS.note,pageUrl:draft.sourceUrl,frameUrl:'https://example.org/frame',selectionText:'Frame passage'}, {id:4,title:'Frame page'});
  const stored={pandataskSettings:settings,[capture.key]:capture.record},pending=new Map();
  let savedNote;
  const request=(url,options)=>{
    if(url.endsWith('/notes') && options.method==='POST') {const body=JSON.parse(options.body);savedNote={...body,id:91,version:1,title:'Accepted note',frontend_url:settings.siteUrl+'/?open_note=91'};return json({note:savedNote,persisted:true},201);}
    if(url.endsWith('/notes/91/assets') && options.method==='POST')return json({message:'Invalid note image request.'},400);
    if(url.endsWith('/notes/91'))return json({note:savedNote});
    return noteApi(url,options);
  };
  let fixture=await ui('popup',{stored,pending,captureId:capture.id,request});
  fixture.input('note-content','Keep accepted content');
  const image=new fixture.dom.window.File([new Uint8Array([1,2,3])],'rejected.png',{type:'image/png'});
  Object.defineProperty(fixture.$('note-images'),'files',{value:[image]});
  fixture.$('note-images').dispatchEvent(new fixture.dom.window.Event('change',{bubbles:true}));
  await until(()=>fixture.$('note-image-list').children.length===1 && !fixture.$('note-reset').disabled);
  fixture.submit('note-form');await until(()=>!fixture.$('note-repair').hidden && !fixture.$('note-repair').disabled);
  assert.equal(fixture.$('note-save').disabled,true);assert.equal(savedNote.sources.length,2);assert.equal(savedNote.sources[1].url,'https://example.org/frame');
  const acceptedBody=fixture.calls.find(({options})=>options.method==='POST').options.body;
  fixture.dom.window.close();fixture=await ui('popup',{stored,pending,captureId:capture.id,request});
  assert.equal(fixture.$('note-repair').disabled,false);assert.equal(fixture.$('note-save').disabled,true);
  fixture.$('note-repair').click();await until(()=>!fixture.$('note-image-list').querySelector('button').disabled);
  fixture.$('note-image-list').querySelector('button').click();fixture.submit('note-form');await until(()=>!fixture.$('note-success').hidden);
  assert.equal(fixture.calls.filter(({options})=>options.method==='POST').length,0);assert.equal(JSON.parse(acceptedBody).capture_id,savedNote.capture_id);assert.equal(pending.size,0);
  fixture.dom.window.close();
});

test('settings never pre-fill the saved password; blank keeps it and a typed value replaces it', async () => {
  const stored = { pandataskSettings: { ...settings, appPassword: 'saved-secret' } };
  const fixture = await ui('options', { stored });
  assert.equal(fixture.$('app-password').value, '');
  assert.match(fixture.$('app-password').placeholder, /blank to keep/i);
  assert.equal(fixture.$('app-password').required, false);
  fixture.input('username', 'renamed-user');
  fixture.submit('settings-form');
  await until(() => stored.pandataskSettings.username === 'renamed-user');
  assert.equal(stored.pandataskSettings.appPassword, 'saved-secret');
  fixture.input('app-password', 'replacement-secret');
  fixture.submit('settings-form');
  await until(() => stored.pandataskSettings.appPassword === 'replacement-secret');
  fixture.dom.window.close();
});

test('Forget connection revokes the site permission and reports success', async () => {
  const stored = { pandataskSettings: settings };
  const fixture = await ui('options', { stored });
  fixture.$('disconnect').click();
  await until(() => !stored.pandataskSettings && fixture.$('status').textContent.includes('was revoked'));
  assert.deepEqual(fixture.permissionRemovals, [{ origins: ['https://tasks.example.org/*'] }]);
  fixture.dom.window.close();
});

test('Forget connection still clears credentials when permission revocation fails, and says how to finish the job', async () => {
  const stored = { pandataskSettings: settings };
  const fixture = await ui('options', { stored, revokeFails: true });
  fixture.$('disconnect').click();
  await until(() => !stored.pandataskSettings && fixture.$('status').textContent.includes('could not be revoked'));
  assert.match(fixture.$('status').textContent, /add-on settings/);
  assert.deepEqual(fixture.permissionRemovals, [{ origins: ['https://tasks.example.org/*'] }]);
  fixture.dom.window.close();
});

test('Forget connection reports a refused permission revocation too', async () => {
  const stored = { pandataskSettings: settings };
  const fixture = await ui('options', { stored, revokeReturnsFalse: true });
  fixture.$('disconnect').click();
  await until(() => !stored.pandataskSettings && fixture.$('status').textContent.includes('could not be revoked'));
  fixture.dom.window.close();
});

test('site permission helpers request and revoke the same origin pattern', async () => {
  let removed;
  globalThis.browser = { permissions: { remove: async (details) => { removed = details; return true; } } };
  assert.equal(await common.revokeSitePermission(settings.siteUrl), true);
  assert.deepEqual(removed, { origins: ['https://tasks.example.org/*'] });
  await common.revokeSitePermission('http://localhost:8123/wordpress');
  assert.deepEqual(removed, { origins: ['http://localhost/*'] });
  delete globalThis.browser;
});

test('action.openPopup is gated by Chromium version 127 and menu creation uses the shared browser helper', async () => {
  const chrome = (version) => `Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 Chrome/${version}.0.0.0 Safari/537.36`;
  assert.equal(common.supportsActionOpenPopup(chrome(126), true), false);
  assert.equal(common.supportsActionOpenPopup(chrome(127), true), true);
  assert.equal(common.supportsActionOpenPopup(chrome(140), true), true);
  assert.equal(common.supportsActionOpenPopup(chrome(140), false), false);
  assert.equal(common.supportsActionOpenPopup('Mozilla/5.0 Firefox/140.0', true), true);
  assert.equal(common.supportsActionOpenPopup('', true), true);
  assert.equal(common.supportsActionOpenPopup(undefined, true), true);
  const background = await readFile(new URL('background.js', root), 'utf8');
  assert.ok(!background.includes('function createMenu'), 'menu creation must go through browserCall');
  assert.match(background, /browserCall\('contextMenus',\s*'create'/);
});

test('toolbar selection is clipped by code point at the 20,000 character limit', async () => {
  const selection = `${'a'.repeat(19999)}🧠${'b'.repeat(20)}`;
  const fixture = await ui('popup', { stored: { pandataskSettings: settings }, selection });
  const expected = `${'a'.repeat(19999)}🧠`;
  assert.equal(fixture.$('selection-preview').textContent, expected);
  assert.equal(JSON.parse(JSON.stringify(fixture.$('selection-preview').textContent)), expected);
  assert.equal(fixture.$('page-warning').hidden, false);
  assert.match(fixture.$('page-warning').textContent, /20,000/);
  fixture.dom.window.close();
});

test('packaged add-on file list matches the manifest, page references and module imports', async () => {
  const manifest = JSON.parse(await readFile(new URL('manifest.json', root), 'utf8'));
  const packageScript = await readFile(new URL('../scripts/package-browser-addon.mjs', import.meta.url), 'utf8');
  const listedSegment = packageScript.match(/source:\s*\[([\s\S]*?)\]/)?.[1];
  assert.ok(listedSegment, 'package script must keep an explicit source list');
  const listed = new Set([...listedSegment.matchAll(/'([^']+)'/g)].map((match) => match[1]));
  for (const icon of Object.values(manifest.icons || {})) listed.add(icon);
  const expected = new Set(['manifest.json', 'README.md', 'PRIVACY.md', 'LICENSE']);
  const addReference = (value) => { if (typeof value === 'string' && value) expected.add(value); };
  Object.values(manifest.icons || {}).forEach(addReference);
  Object.values(manifest.action?.default_icon || {}).forEach(addReference);
  addReference(manifest.action?.default_popup);
  addReference(manifest.options_ui?.page);
  addReference(manifest.background?.service_worker);
  (manifest.background?.scripts || []).forEach(addReference);
  for (const page of ['popup.html', 'options.html']) {
    const html = await readFile(new URL(page, root), 'utf8');
    for (const match of html.matchAll(/(?:src|href)="([^"]+)"/g)) {
      const reference = match[1];
      if (!/^(?:https?:|data:|#)/.test(reference)) addReference(reference);
    }
  }
  const queue = [...expected].filter((file) => file.endsWith('.js'));
  const visited = new Set();
  while (queue.length) {
    const file = queue.shift();
    if (visited.has(file)) continue;
    visited.add(file);
    const source = await readFile(new URL(file, root), 'utf8');
    for (const match of source.matchAll(/(?:from\s+|import\s*\(\s*)'(\.[^']+)'/g)) {
      const imported = match[1].replace(/^\.\//, '');
      if (imported.endsWith('.js') && !expected.has(imported)) { expected.add(imported); queue.push(imported); }
    }
  }
  assert.ok(!expected.has('identity.json'), 'identity.json is build-time source, not a runtime file');
  assert.deepEqual([...listed].sort(), [...expected].sort());
});

test('packaged README does not name the IARF and identity and privacy notes exist', async () => {
  const readme = await readFile(new URL('README.md', root), 'utf8');
  assert.ok(!/iarf/i.test(readme), 'packaged README must not name the IARF');
  const identityDoc = await readFile(new URL('IDENTITY.md', root), 'utf8');
  assert.match(identityDoc, /Mozilla/);
  assert.match(identityDoc, /the maintainer's Mozilla account/);
  assert.doesNotMatch(identityDoc, /to be recorded/, 'every ownership line is filled in');
  const privacy = await readFile(new URL('PRIVACY.md', root), 'utf8');
  for (const permission of ['activeTab', 'scripting', 'storage', 'contextMenus', 'optional_host_permissions']) {
    assert.ok(privacy.includes(permission), `privacy policy must justify ${permission}`);
  }
  assert.match(privacy, /24 hours without edits/, 'privacy policy must describe the sliding 24-hour expiry the code implements');
  assert.doesNotMatch(privacy, /kept for up to 24 hours/, 'privacy policy must not promise a fixed 24-hour expiry');
  assert.doesNotMatch(privacy, /expire after 24 hours\./, 'privacy policy must not promise a fixed 24-hour expiry');
});

test('unfinished notes older than 30 days are flagged by age with a Delete action and are kept', async () => {
  const account = JSON.stringify([settings.siteUrl, settings.username]);
  const day = 24 * 60 * 60 * 1000;
  const agedCreated = new Date(Date.now() - 45 * day).toISOString();
  const aged = { account, captureId: 'aged-capture-001', createdAt: agedCreated, updatedAt: agedCreated, payload: { phase: 'draft', draft: { title: 'Old note with image', content: 'old text', sourceUrl: 'https://example.org/old', selectedText: '', referenceUrl: '' }, assets: [{ filename: 'old.png', content_base64: 'AA==' }] } };
  const freshCreated = new Date(Date.now() - 2 * day).toISOString();
  const fresh = { account, captureId: 'fresh-capture-01', createdAt: freshCreated, updatedAt: freshCreated, payload: { phase: 'draft', draft: { title: 'Recent note', content: 'recent text', sourceUrl: 'https://example.org/recent', selectedText: '', referenceUrl: '' }, assets: [] } };
  const pending = new Map([
    [JSON.stringify([account, aged.captureId]), aged],
    [JSON.stringify([account, fresh.captureId]), fresh],
  ]);
  const fixture = await ui('popup', { stored: { pandataskSettings: settings }, pending, request: noteApi });
  fixture.$('capture-note-mode').click();
  await until(() => !fixture.$('note-pending').hidden && fixture.$('note-pending-list').textContent.includes('Old note with image'));
  const listText = fixture.$('note-pending-list').textContent;
  assert.match(listText, /Kept for 45 days\. Delete it or resume and save it\./);
  assert.match(listText, /Recent note/);
  assert.match(listText, /Kept for 2 days/);
  const deleteButtons = [...fixture.$('note-pending-list').querySelectorAll('button')].filter((button) => button.textContent === 'Delete');
  assert.equal(deleteButtons.length, 1);
  assert.ok(pending.has(JSON.stringify([account, aged.captureId])), 'an aged draft must not be deleted silently');
  fixture.dom.window.close();
});
